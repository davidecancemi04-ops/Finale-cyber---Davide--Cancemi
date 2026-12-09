<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class Art20LoginRateLimiterTest extends TestCase
{
    private function login(string $ip, string $email, string $password = 'sbagliata')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['email' => $email, 'password' => $password]);
    }

    // acc1: limiter 'login' a 5/min con chiave email|IP, collegato a Fortify e alla rotta
    public function test_login_limiter_is_5_per_minute_and_wired_to_fortify_and_route(): void
    {
        $this->assertSame('login', config('fortify.limiters.login'));
        $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/login', 'POST'));
        $this->assertContains('throttle:login', $route->gatherMiddleware());

        $req = \Illuminate\Http\Request::create('/login', 'POST', ['email' => 'A@x.it'], [], [], ['REMOTE_ADDR' => '10.20.0.1']);
        $limit = RateLimiter::limiter('login')($req);
        $this->assertSame(5, $limit->maxAttempts);
        $this->assertSame(60, $limit->decaySeconds);
        $this->assertSame('a@x.it|10.20.0.1', $limit->key);
    }

    // acc2 + SEC01: il 6o tentativo e' 429 con Retry-After
    public function test_sixth_login_attempt_returns_429_with_retry_after(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->assertNotSame(429, $this->login('10.20.1.1', $user->email)->getStatusCode());
        }
        $r = $this->login('10.20.1.1', $user->email);
        $r->assertStatus(429)->assertHeader('Retry-After');
        $this->assertGreaterThan(0, (int) $r->headers->get('Retry-After'));
    }

    // acc3: dopo la finestra (tempo simulato) il login corretto funziona
    public function test_correct_login_works_after_window_expires(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->login('10.20.2.1', $user->email);
        }
        $this->login('10.20.2.1', $user->email, 'password')->assertStatus(429);
        $this->assertGuest();

        $this->travel(61)->seconds();

        $this->login('10.20.2.1', $user->email, 'password')->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    // acc1 (chiave email|IP): altro IP o altra email hanno contatori separati
    public function test_counters_are_separate_per_ip_and_per_email(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        for ($i = 0; $i < 6; $i++) {
            $this->login('10.20.3.1', $a->email);
        }
        $this->login('10.20.3.1', $a->email)->assertStatus(429);
        $this->assertNotSame(429, $this->login('10.20.3.2', $a->email)->getStatusCode());
        $this->assertNotSame(429, $this->login('10.20.3.1', $b->email)->getStatusCode());
    }

    // robustezza: email maiuscole non aggirano il limite
    public function test_email_case_does_not_bypass_limit(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->login('10.20.4.1', $i % 2 ? strtoupper($user->email) : $user->email);
        }
        $this->login('10.20.4.1', strtoupper($user->email))->assertStatus(429);
    }

    // robustezza: input vuoto o di tipo sbagliato non causa 500; 429 senza dati sensibili
    public function test_wrong_type_or_empty_input_no_crash_and_429_body_clean(): void
    {
        $r = $this->withServerVariables(['REMOTE_ADDR' => '10.20.5.1'])
            ->post('/login', ['email' => ['a'], 'password' => ['b']]);
        $this->assertLessThan(500, $r->getStatusCode());
        $r = $this->withServerVariables(['REMOTE_ADDR' => '10.20.5.1'])->post('/login', []);
        $this->assertLessThan(500, $r->getStatusCode());

        $user = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->login('10.20.5.2', $user->email, 'segretoXYZ');
        }
        $r = $this->login('10.20.5.2', $user->email, 'segretoXYZ');
        $r->assertStatus(429);
        $this->assertStringNotContainsString('segretoXYZ', $r->getContent());
        $this->assertStringNotContainsString($user->email, $r->getContent());
        $this->assertStringNotContainsString('10.20.5.2', $r->getContent());
    }

    // robustezza tempo: a meta' finestra resta bloccato, Retry-After mai oltre 60s
    public function test_still_blocked_mid_window_and_retry_after_not_above_window(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->login('10.20.6.1', $user->email);
        }
        $this->travel(30)->seconds();
        $r = $this->login('10.20.6.1', $user->email, 'password');
        $r->assertStatus(429);
        $this->assertLessThanOrEqual(60, (int) $r->headers->get('Retry-After'));
        $this->assertGuest();
    }
}
