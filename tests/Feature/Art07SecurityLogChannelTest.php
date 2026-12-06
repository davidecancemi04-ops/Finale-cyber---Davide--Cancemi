<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class Art07SecurityLogChannelTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'art07_' . uniqid();
        mkdir($this->dir);
        config(['logging.channels.security.path' => $this->dir . DIRECTORY_SEPARATOR . 'security.log']);
        Log::forgetChannel('security');
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('security');
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function content(): string
    {
        $out = '';
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            $out .= file_get_contents($f);
        }
        return $out;
    }

    // acc1: canale security daily, file security.log, retention 30 giorni
    public function test_security_channel_is_daily_with_30_days_retention(): void
    {
        $cfg = config('logging.channels.security');
        $this->assertIsArray($cfg);
        $this->assertSame('daily', $cfg['driver']);
        $this->assertSame(30, (int) $cfg['days']);
        $this->assertStringEndsWith('security.log', (string) (include base_path('config/logging.php'))['channels']['security']['path']);
    }

    // acc2: la riga contiene timestamp, IP, evento
    public function test_line_contains_timestamp_ip_and_event(): void
    {
        // la richiesta corrente dell'app deve avere l'IP atteso
        $this->app->instance('request', \Illuminate\Http\Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.7']));
        Log::channel('security')->info('login_failed', ['email' => 'a@b.it']);
        $c = $this->content();
        $this->assertStringContainsString('login_failed', $c);
        $this->assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $c);
        $this->assertStringContainsString('203.0.113.7', $c);
    }

    // SEC03: segnaposto nel messaggio non devono rivelare valori sensibili
    public function test_placeholders_in_message_do_not_leak_sensitive_values(): void
    {
        Log::channel('security')->warning('prova {password} {Token} {nested} login_failed', [
            'password' => 'Segreta123',
            'Token' => 'TokUpper456',
            'nested' => ['api_key' => 'NestedKey789'],
        ]);
        $c = $this->content();
        $this->assertStringContainsString('login_failed', $c);
        foreach (['Segreta123', 'TokUpper456', 'NestedKey789'] as $v) {
            $this->assertStringNotContainsString($v, $c);
        }
    }

    // falso positivo: "racconto" resta visibile, "conto_corrente" no
    public function test_racconto_visible_and_conto_corrente_redacted(): void
    {
        Log::channel('security')->info('evt', ['racconto' => 'storia_visibile', 'conto_corrente' => 'CC_segreto_1']);
        $c = $this->content();
        $this->assertStringContainsString('storia_visibile', $c);
        $this->assertStringNotContainsString('CC_segreto_1', $c);
    }

    // log injection: CR/LF nel messaggio non creano righe false
    public function test_newline_in_message_does_not_create_fake_line(): void
    {
        Log::channel('security')->info("evil\n[2026-01-01] fake");
        $lines = array_filter(preg_split('/\R/', trim($this->content())));
        $this->assertCount(1, $lines);
    }

    // acc2: id utente se presente
    public function test_line_contains_user_id_when_authenticated(): void
    {
        $user = new \App\Models\User();
        $user->id = 4242;
        $this->actingAs($user);
        Log::channel('security')->info('role_changed');
        $this->assertStringContainsString('4242', $this->content());
    }

    // acc2 limite: senza utente autenticato non crasha e non inventa un id
    public function test_anonymous_event_has_no_invented_user_id(): void
    {
        Log::channel('security')->info('anon_event');
        $c = $this->content();
        $this->assertStringContainsString('anon_event', $c);
        $this->assertDoesNotMatchRegularExpression('/"user_id":\s*[1-9]\d*/', $c);
    }

    // acc3 + SEC03: valori sensibili mai scritti
    public function test_sensitive_values_never_written(): void
    {
        Log::channel('security')->info('evt', [
            'password' => 'SuperSegreta123!',
            'password_confirmation' => 'SuperSegreta123!',
            'current_password' => 'VecchiaPwd999!',
            'token' => 'tok_abc123',
            '_token' => 'csrf_xyz789',
            'api_key' => 'key_live_555',
            'apikey' => 'key_live_556',
            'secret' => 'sec_val_1',
            'remember_token' => 'rem_val_2',
            'iban' => 'IT60X0542811101000000123456',
            'card' => '4111111111111111',
            'cvv' => '987',
            'amount' => '1234.56',
            'importo' => '7777.77',
            'email' => 'visibile@example.com',
        ]);
        $c = $this->content();
        foreach (['SuperSegreta123!', 'VecchiaPwd999!', 'tok_abc123', 'csrf_xyz789', 'key_live_555', 'key_live_556',
            'sec_val_1', 'rem_val_2', 'IT60X0542811101000000123456', '4111111111111111', '1234.56', '7777.77'] as $v) {
            $this->assertStringNotContainsString($v, $c, "valore sensibile $v presente nel log");
        }
        $this->assertStringContainsString('visibile@example.com', $c);
    }

    // SEC03: chiavi annidate e case-insensitive
    public function test_nested_and_case_insensitive_keys_are_redacted(): void
    {
        Log::channel('security')->info('evt', [
            'request' => ['PassWord' => 'Nested!Pwd1', 'data' => ['API_KEY' => 'nested_key_9', 'IBAN' => 'DE89370400440532013000']],
            'Token' => 'UpperTok_1',
        ]);
        $c = $this->content();
        foreach (['Nested!Pwd1', 'nested_key_9', 'DE89370400440532013000', 'UpperTok_1'] as $v) {
            $this->assertStringNotContainsString($v, $c);
        }
    }

    // robustezza: context vuoto, null, valori di tipo strano non causano crash
    public function test_empty_and_odd_context_do_not_crash(): void
    {
        Log::channel('security')->info('empty_ctx', []);
        Log::channel('security')->info('odd_ctx', ['password' => null, 'token' => ['a', 'b'], 'n' => 0, 'x' => false]);
        $c = $this->content();
        $this->assertStringContainsString('empty_ctx', $c);
        $this->assertStringContainsString('odd_ctx', $c);
    }

    // robustezza: valore sensibile molto lungo non compare
    public function test_very_long_sensitive_value_not_written(): void
    {
        $long = 'Z' . str_repeat('k', 5000) . 'END';
        Log::channel('security')->info('long', ['secret' => $long]);
        $this->assertStringNotContainsString('kkkkkkkkkkkkkkkk', $this->content());
    }

    // robustezza: nessun dato sensibile scritto da una eccezione nel context
    public function test_exception_context_does_not_leak_sensitive_values(): void
    {
        Log::channel('security')->warning('err', ['password' => 'LeakPwd!77', 'exception' => 'boom']);
        $this->assertStringNotContainsString('LeakPwd!77', $this->content());
    }

    // isolamento: non scrive su laravel.log
    public function test_security_events_not_written_to_laravel_log(): void
    {
        $file = storage_path('logs/laravel.log');
        $before = file_exists($file) ? filesize($file) : 0;
        Log::channel('security')->info('isolated_evt_art07');
        clearstatcache();
        $after = file_exists($file) ? filesize($file) : 0;
        $this->assertSame($before, $after);
    }
}
