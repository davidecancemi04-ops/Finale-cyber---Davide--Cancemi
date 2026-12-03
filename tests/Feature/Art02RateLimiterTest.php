<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class Art02RateLimiterTest extends TestCase
{
    private function search(string $ip, string $q = 'test')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->get(route('articles.search', ['query' => $q]));
    }

    // acc1: limiter nominato sulla ricerca, 30/min per IP
    public function test_search_route_uses_named_limiter_30_per_minute(): void
    {
        $route = app('router')->getRoutes()->getByName('articles.search');
        $this->assertContains('throttle:search', $route->gatherMiddleware());

        $limit = RateLimiter::limiter('search')(request());
        $this->assertSame(30, $limit->maxAttempts);
        $this->assertSame(60, $limit->decaySeconds);
    }

    // acc2: limiter globale sul gruppo web, 120/min per IP
    public function test_global_limiter_on_web_group_120_per_minute(): void
    {
        $limit = RateLimiter::limiter('global')(request());
        $this->assertSame(120, $limit->maxAttempts);
        $this->assertSame(60, $limit->decaySeconds);

        for ($i = 0; $i < 120; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])->get('/')->assertOk();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])->get('/')
            ->assertStatus(429)->assertHeader('Retry-After');
    }

    // acc3 + SEC01: la 31esima ricerca nel minuto e' 429 con Retry-After
    public function test_31st_search_in_same_minute_returns_429_with_retry_after(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->assertNotSame(429, $this->search('10.0.0.1')->getStatusCode());
        }
        $r = $this->search('10.0.0.1');
        $r->assertStatus(429)->assertHeader('Retry-After');
        $this->assertGreaterThan(0, (int) $r->headers->get('Retry-After'));
    }

    // acc4: scaduta la finestra torna 200 (tempo simulato)
    public function test_search_works_again_after_window_expires(): void
    {
        for ($i = 0; $i < 31; $i++) {
            $this->search('10.0.0.2');
        }
        $this->search('10.0.0.2')->assertStatus(429);

        $this->travel(61)->seconds();

        $this->search('10.0.0.2')->assertOk();
    }

    // acc5: contatori separati per IP
    public function test_different_ips_have_separate_counters(): void
    {
        for ($i = 0; $i < 31; $i++) {
            $this->search('10.0.0.3');
        }
        $this->search('10.0.0.3')->assertStatus(429);
        $this->search('10.0.0.4')->assertOk();
    }

    // robustezza: query vuota/assente non crasha, 429 senza dati sensibili
    public function test_empty_or_missing_query_does_not_crash_and_429_body_is_clean(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])->get('/articles/search')->assertOk();
        $this->search('10.0.0.5', '')->assertOk();

        for ($i = 0; $i < 30; $i++) {
            $this->search('10.0.0.5');
        }
        $r = $this->search('10.0.0.5', 'segreto');
        $r->assertStatus(429);
        $this->assertStringNotContainsString('segreto', $r->getContent());
        $this->assertStringNotContainsString('10.0.0.5', $r->getContent());
    }
}
