<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * ART21 - Bonus 2 header anti-clickjacking (SEC10).
 */
class Art21SecurityHeadersTest extends TestCase
{
    use DatabaseTransactions;

    private function assertFrameHeaders($response): void
    {
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
        $this->assertSame("frame-ancestors 'self'", $response->headers->get('Content-Security-Policy'));
    }

    private function ip(string $ip)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    // acc + SEC10: home e pagina di login
    public function test_home_and_login_have_frame_headers(): void
    {
        $this->assertFrameHeaders($this->ip('10.21.0.1')->get('/'));
        $this->assertFrameHeaders($this->ip('10.21.0.1')->get('/login'));
    }

    // SEC10: anche sulle 404 (risposta d'errore)
    public function test_404_has_frame_headers(): void
    {
        $r = $this->ip('10.21.0.2')->get('/pagina-inesistente-art21');
        $r->assertStatus(404);
        $this->assertFrameHeaders($r);
    }

    // SEC10: anche sulle POST (nei test il CSRF e' disattivato: qui 422 di validazione) e sul login con credenziali errate
    public function test_post_responses_have_frame_headers(): void
    {
        $r = $this->ip('10.21.0.3')->post('/login', ['email' => '', 'password' => '']);
        $this->assertFrameHeaders($r);
        $r = $this->ip('10.21.0.3')->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class)
            ->post('/login', ['email' => 'x@x.it', 'password' => 'sbagliata']);
        $this->assertFrameHeaders($r);
    }

    // SEC10: anche sulla 429 del throttle e fuori dal gruppo web (/up)
    public function test_429_and_up_have_frame_headers(): void
    {
        $last = null;
        for ($i = 0; $i < 6; $i++) {
            $last = $this->ip('10.21.0.4')->post('/login', ['email' => 'a@a.it', 'password' => 'x']);
        }
        $this->assertSame(429, $last->getStatusCode());
        $this->assertFrameHeaders($last);
        $this->assertFrameHeaders($this->ip('10.21.0.5')->get('/up'));
    }

    // L'editor Tiny non deve rompersi: la CSP contiene solo frame-ancestors
    public function test_csp_has_only_frame_ancestors(): void
    {
        $csp = $this->ip('10.21.0.6')->get('/')->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('script-src', $csp);
        $this->assertStringNotContainsString('default-src', $csp);
        $this->assertStringNotContainsString(';', $csp);
    }

    // acc: la pagina con l'editor risponde 200 con lo script tinymce e gli header
    public function test_editor_page_works_with_headers(): void
    {
        $writer = User::factory()->create(['is_writer' => 1]);
        $r = $this->ip('10.21.0.7')->actingAs($writer)->get('/articles/create');
        $r->assertStatus(200);
        $r->assertSee('cdn.tiny.cloud', false);
        $r->assertSee('tinymce.init', false);
        $this->assertFrameHeaders($r);
    }
}
