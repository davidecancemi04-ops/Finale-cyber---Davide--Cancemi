<?php

namespace Tests\Feature;

use Tests\TestCase;

class Art03IpBlockTest extends TestCase
{
    private function hit(string $ip, string $uri)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->get($uri);
    }

    private function search(string $ip)
    {
        return $this->hit($ip, route('articles.search', ['query' => 'test']));
    }

    /** Esaurisce il limiter 'search' (30 ok) e produce $n risposte 429. */
    private function produce429(string $ip, int $n, bool $fillFirst = true): void
    {
        if ($fillFirst) {
            for ($i = 0; $i < 30; $i++) {
                $this->search($ip);
            }
        }
        for ($i = 0; $i < $n; $i++) {
            $this->search($ip)->assertStatus(429);
        }
    }

    // acc1: dopo 10 risposte 429 in un minuto, 429 su ogni rotta web (almeno 2 diverse)
    public function test_ten_429_in_a_minute_block_ip_on_every_web_route(): void
    {
        $this->produce429('10.1.0.1', 10);

        $this->hit('10.1.0.1', '/')->assertStatus(429);
        $this->hit('10.1.0.1', '/careers')->assertStatus(429);
        $this->hit('10.1.0.1', '/articles/index')->assertStatus(429);
        $this->search('10.1.0.1')->assertStatus(429);
    }

    // SEC01: la risposta di blocco ha Retry-After valido, senza dati sensibili
    public function test_block_response_has_retry_after_and_no_sensitive_data(): void
    {
        $this->produce429('10.1.0.2', 10);

        $r = $this->hit('10.1.0.2', '/');
        $r->assertStatus(429)->assertHeader('Retry-After');
        $retry = (int) $r->headers->get('Retry-After');
        $this->assertGreaterThan(0, $retry);
        $this->assertLessThanOrEqual(600, $retry);
        $this->assertStringNotContainsString('10.1.0.2', $r->getContent());
    }

    // acc2: passati 10 minuti l'accesso torna normale
    public function test_access_returns_normal_after_10_minutes(): void
    {
        $this->produce429('10.1.0.3', 10);
        $this->hit('10.1.0.3', '/')->assertStatus(429);

        $this->travel(10)->minutes();
        $this->travel(1)->seconds();

        $this->hit('10.1.0.3', '/')->assertOk();
        $this->hit('10.1.0.3', '/articles/index')->assertOk();
    }

    // limite: appena prima dei 10 minuti e' ancora bloccato
    public function test_still_blocked_just_before_10_minutes(): void
    {
        $this->produce429('10.1.0.4', 10);

        $this->travel(599)->seconds();

        $this->hit('10.1.0.4', '/')->assertStatus(429);
    }

    // acc3: un altro IP non e' bloccato
    public function test_other_ip_is_not_blocked(): void
    {
        $this->produce429('10.1.0.5', 10);
        $this->hit('10.1.0.5', '/')->assertStatus(429);

        $this->hit('10.1.0.6', '/')->assertOk();
        $this->search('10.1.0.6')->assertOk();
    }

    // limite: 9 risposte 429 non bloccano
    public function test_nine_429_do_not_block(): void
    {
        $this->produce429('10.1.0.7', 9);

        $this->hit('10.1.0.7', '/')->assertOk();
        $this->hit('10.1.0.7', '/articles/index')->assertOk();
    }

    // limite: 429 sparsi su piu' di un minuto non bloccano
    public function test_429_spread_over_more_than_a_minute_do_not_block(): void
    {
        $this->produce429('10.1.0.8', 5);

        $this->travel(61)->seconds();

        // finestra del limiter search resettata: di nuovo 30 ok poi 5 429
        $this->produce429('10.1.0.8', 5);

        $this->hit('10.1.0.8', '/')->assertOk();
        $this->hit('10.1.0.8', '/articles/index')->assertOk();
    }

    // robustezza tempo: il blocco non viene esteso/rimosso da richieste durante il blocco
    public function test_requests_during_block_do_not_extend_it_beyond_10_minutes(): void
    {
        $this->produce429('10.1.0.9', 10);

        $this->travel(5)->minutes();
        $this->hit('10.1.0.9', '/')->assertStatus(429);

        $this->travel(5)->minutes();
        $this->travel(1)->seconds();

        $this->hit('10.1.0.9', '/')->assertOk();
    }
}
