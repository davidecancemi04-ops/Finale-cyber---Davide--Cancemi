<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\HttpService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * ART11 / SEC04 - HttpService: allowlist da config('http.allowed_hosts') con ruolo richiesto.
 * Assunzione: HttpService accetta un Client Guzzle iniettabile (costruttore opzionale o container).
 */
class Art11HttpServiceRoleTest extends TestCase
{
    use RefreshDatabase;

    private const FIN = 'http://internal.finance:8001/user-data.php';
    private const NEWS = 'https://newsapi.org/v2/top-headlines?country=it';

    private array $history = [];
    private MockHandler $mock;

    protected function setUp(): void
    {
        parent::setUp();
        config(['http.allowed_hosts' => ['newsapi.org' => null, 'internal.finance' => 'admin']]);
        config(['app.url' => 'http://cyber.blog:8000']);
        $this->history = [];
        $this->mock = new MockHandler([new Response(200, [], 'BODY-OK'), new Response(200, [], 'BODY-OK')]);
    }

    private function service(): HttpService
    {
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $client = new Client(['handler' => $stack]);
        $this->app->instance(Client::class, $client); // container
        return new HttpService($client);              // costruttore
    }

    private function asUser(?bool $admin): void
    {
        if ($admin === null) {
            return;
        }
        $this->actingAs(User::factory()->create(['is_admin' => $admin]));
    }

    private function assertNoRequestSent(): void
    {
        $this->assertCount(0, $this->history, 'Nessuna richiesta HTTP deve partire');
        $this->assertCount(2, $this->mock, 'Il MockHandler non deve essere consumato');
    }

    private function assertDenied(callable $fn): void
    {
        try {
            $r = $fn();
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            return;
        }
        $this->assertNotSame('BODY-OK', $r);
        $this->fail('Atteso HttpException 403, ricevuto: ' . var_export($r, true));
    }

    public function test_config_http_allowed_hosts_esiste(): void
    {
        $this->assertIsArray(config('http.allowed_hosts'));
        $this->assertArrayHasKey('internal.finance', config('http.allowed_hosts'));
    }

    public function test_admin_puo_richiedere_internal_finance(): void
    {
        $this->asUser(true);
        $svc = $this->service();
        $this->assertSame('BODY-OK', $svc->getRequest(self::FIN));
        $this->assertCount(1, $this->history);
    }

    public function test_writer_negato_su_internal_finance_senza_richiesta(): void
    {
        $this->asUser(false);
        $svc = $this->service();
        $this->assertDenied(fn () => $svc->getRequest(self::FIN));
        $this->assertNoRequestSent();
    }

    public function test_guest_negato_su_internal_finance_senza_richiesta(): void
    {
        $svc = $this->service();
        $this->assertDenied(fn () => $svc->getRequest(self::FIN));
        $this->assertNoRequestSent();
    }

    public function test_writer_puo_richiedere_newsapi(): void
    {
        $this->asUser(false);
        $svc = $this->service();
        $this->assertSame('BODY-OK', $svc->getRequest(self::NEWS));
        $this->assertCount(1, $this->history);
    }

    public function test_guest_puo_richiedere_newsapi(): void
    {
        $svc = $this->service();
        $this->assertSame('BODY-OK', $svc->getRequest(self::NEWS));
        $this->assertCount(1, $this->history);
    }

    public function test_host_non_in_allowlist_negato_senza_richiesta(): void
    {
        $this->asUser(true);
        $svc = $this->service();
        $r = null;
        try {
            $r = $svc->getRequest('http://evil.example/x');
        } catch (\Throwable $e) {
            // eccezione accettata
        }
        $this->assertNotSame('BODY-OK', $r);
        $this->assertNoRequestSent();
    }

    public function test_allowlist_letta_da_config_non_hardcoded(): void
    {
        config(['http.allowed_hosts' => ['solo.example' => null]]);
        $this->asUser(true);
        $svc = $this->service();
        $r = null;
        try {
            $r = $svc->getRequest(self::NEWS); // prima era consentito, ora fuori config
        } catch (\Throwable $e) {
        }
        $this->assertNotSame('BODY-OK', $r);
        $this->assertNoRequestSent();
    }

    public function test_referer_inviato_sulle_richieste_consentite(): void
    {
        $this->asUser(true);
        $svc = $this->service();
        $svc->getRequest(self::FIN);
        $this->assertCount(1, $this->history);
        $this->assertSame('http://cyber.blog:8000', $this->history[0]['request']->getHeaderLine('Referer'));
    }

    public function test_dashboard_admin_mostra_dati_finanziari(): void
    {
        $payload = ['users' => [[
            'user_id' => 1,
            'username' => 'finuser-xyz',
            'account_balance' => 4242,
            'transactions' => [['date' => '2024-01-01', 'description' => 'acquisto', 'amount' => 10]],
            'credit_card' => ['card_number' => '4111111111111111', 'expiry_date' => '12/30', 'cvv' => '123'],
        ]]];
        $mock = new MockHandler([new Response(200, [], json_encode($payload))]);
        $this->app->instance(Client::class, new Client(['handler' => HandlerStack::create($mock)]));

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)
            ->get('http://internal.admin:8000/admin/dashboard')
            ->assertOk()
            ->assertSee('finuser-xyz')
            ->assertSee('4242');
    }
}
