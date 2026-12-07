<?php

namespace Tests\Feature;

use App\Livewire\LatestNews;
use App\Services\HttpService;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * ART10 / SEC04 - LatestNews con whitelist di fonti.
 * Assunzione: config('news.sources') = [chiave => URL] (config/news.php).
 * HttpService usa Guzzle diretto (non Http facade): si mocka il servizio.
 */
class Art10LatestNewsWhitelistTest extends TestCase
{
    private const IT = 'https://newsapi.org/v2/top-headlines?country=it';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('news.sources', [
            'it' => self::IT,
            'gb' => 'https://newsapi.org/v2/top-headlines?country=gb',
            'us' => 'https://newsapi.org/v2/top-headlines?country=us',
        ]);
    }

    private function neverCalls(): void
    {
        $mock = Mockery::mock(HttpService::class);
        $mock->shouldNotReceive('getRequest');
        $this->app->instance(HttpService::class, $mock);
    }

    public function test_chiave_valida_chiama_url_mappato_da_config_e_popola_news(): void
    {
        $mock = Mockery::mock(HttpService::class);
        $mock->shouldReceive('getRequest')->once()
            ->withArgs(fn ($url) => is_string($url) && str_starts_with($url, self::IT))
            ->andReturn(json_encode(['articles' => [['title' => 'T', 'description' => 'D', 'url' => 'https://x.test']]]));
        $this->app->instance(HttpService::class, $mock);

        Livewire::test(LatestNews::class)
            ->set('selectedApi', 'it')
            ->call('fetchNews')
            ->assertHasNoErrors()
            ->assertSet('news.articles.0.title', 'T');
    }

    public function test_api_key_configurata_viene_accodata_all_url(): void
    {
        config()->set('news.api_key', 'TESTKEY123');
        $mock = Mockery::mock(HttpService::class);
        $mock->shouldReceive('getRequest')->once()
            ->withArgs(fn ($url) => $url === self::IT . '&apiKey=TESTKEY123')
            ->andReturn(json_encode(['articles' => []]));
        $this->app->instance(HttpService::class, $mock);

        Livewire::test(LatestNews::class)
            ->set('selectedApi', 'it')
            ->call('fetchNews')
            ->assertHasNoErrors();
    }

    public function test_chiave_sconosciuta_errore_validazione_nessuna_richiesta(): void
    {
        $this->neverCalls();
        Livewire::test(LatestNews::class)
            ->set('selectedApi', 'xx')
            ->call('fetchNews')
            ->assertHasErrors('selectedApi');
    }

    public function test_url_completo_rifiutato_come_chiave_non_valida(): void
    {
        $this->neverCalls();
        foreach (['http://internal.finance:8001/user-data.php', self::IT, 'https://evil.test/'] as $url) {
            Livewire::test(LatestNews::class)
                ->set('selectedApi', $url)
                ->call('fetchNews')
                ->assertHasErrors('selectedApi');
        }
    }

    public function test_vuoto_null_e_tipo_sbagliato_rifiutati(): void
    {
        $this->neverCalls();
        foreach ([null, '', '   ', ['it'], 0, true] as $value) {
            Livewire::test(LatestNews::class)
                ->set('selectedApi', $value)
                ->call('fetchNews')
                ->assertHasErrors('selectedApi');
        }
    }

    public function test_chiave_case_e_spazi_non_ammessi_come_varianti(): void
    {
        $this->neverCalls();
        foreach (['IT', ' it', 'it ', 'it&x=1', '../it'] as $value) {
            Livewire::test(LatestNews::class)
                ->set('selectedApi', $value)
                ->call('fetchNews')
                ->assertHasErrors('selectedApi');
        }
    }

    public function test_sec04_nessun_valore_client_passato_come_url(): void
    {
        $mock = Mockery::mock(HttpService::class);
        $mock->shouldReceive('getRequest')->once()
            ->withArgs(fn ($url) => in_array(explode('&', $url)[0], array_values(config('news.sources')), true))
            ->andReturn('{"articles":[]}');
        $this->app->instance(HttpService::class, $mock);

        Livewire::test(LatestNews::class)->set('selectedApi', 'gb')->call('fetchNews')->assertHasNoErrors();
    }

    public function test_config_reale_ha_solo_chiavi_e_nessuna_api_key_hardcoded(): void
    {
        $this->assertFileExists(config_path('news.php'));
        $sources = require config_path('news.php');
        $this->assertArrayHasKey('sources', $sources);
        $this->assertEqualsCanonicalizing(['it', 'gb', 'us'], array_keys($sources['sources']));
        $this->assertDoesNotMatchRegularExpression('/apiKey=[A-Za-z0-9_]{6,}/i', file_get_contents(config_path('news.php')));
    }

    public function test_view_select_usa_chiavi_non_url(): void
    {
        $blade = file_get_contents(resource_path('views/livewire/latest-news.blade.php'));
        $this->assertStringNotContainsString('value="http', $blade);
        $this->assertStringNotContainsString('apiKey=', $blade);
        foreach (['it', 'gb', 'us'] as $k) {
            $this->assertStringContainsString('value="' . $k . '"', $blade);
        }
    }
}
