<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * ART14 - CH5: sanitizzazione HTML del body al salvataggio (store + update).
 * Test sul comportamento dell'endpoint reale, non sulla libreria.
 */
class Art14HtmlSanitizeTest extends TestCase
{
    use DatabaseTransactions;

    private User $writer;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'null']);
        Storage::fake();
        $this->writer = User::factory()->create(['is_writer' => true]);
        $this->category = Category::create(['name' => 'ch5-' . uniqid()]);
    }

    private function payload(array $over = []): array
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        return array_merge([
            'title' => 'Titolo ch5 ' . uniqid(),
            'subtitle' => 'Sottotitolo ch5',
            'body' => '<p>Corpo di prova valido</p>',
            'image' => UploadedFile::fake()->createWithContent('a.png', $png),
            'category' => $this->category->id,
            'tags' => 'uno, due',
        ], $over);
    }

    private function store(array $over = [])
    {
        return $this->actingAs($this->writer)->post(route('articles.store'), $this->payload($over));
    }

    private function storedBody(string $title): string
    {
        return (string) Article::where('title', $title)->firstOrFail()->body;
    }

    private function saveAndGetBody(string $body): string
    {
        $title = 'Titolo ch5 ' . uniqid();
        $this->store(['title' => $title, 'body' => $body])->assertSessionHasNoErrors();
        return $this->storedBody($title);
    }

    private function norm(string $html): string
    {
        return preg_replace('/\s*\/>/', '>', trim($html));
    }

    // acc2 + SEC06: tag script rimosso
    public function test_script_tag_is_removed_on_store(): void
    {
        $out = $this->saveAndGetBody('<p>ciao mondo</p><script>alert(1)</script>');
        $this->assertStringNotContainsStringIgnoringCase('<script', $out);
        $this->assertStringNotContainsString('alert(1)', $out);
        $this->assertStringContainsString('ciao mondo', $out);
    }

    // acc2 + SEC06: attributi on* rimossi
    public function test_on_attributes_are_removed_on_store(): void
    {
        $out = $this->saveAndGetBody('<p onclick="alert(1)" onmouseover="x()">testo lungo</p><img src="https://example.com/a.png" onerror="alert(2)" alt="a">');
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $out);
        $this->assertStringNotContainsString('alert', $out);
        $this->assertStringContainsString('testo lungo', $out);
    }

    // acc2 + SEC06: URL javascript: rimossi (anche offuscati) da href e src
    public function test_javascript_urls_are_removed_on_store(): void
    {
        foreach ([
            '<a href="javascript:alert(1)">click qui</a>',
            '<a href="JaVaScRiPt:alert(1)">click qui</a>',
            '<a href="  java&#115;cript:alert(1)">click qui</a>',
            '<a href="&#x6A;avascript:alert(1)">click qui</a>',
            '<img src="javascript:alert(1)" alt="x">',
        ] as $html) {
            $out = $this->saveAndGetBody("<p>testo</p>$html");
            $this->assertDoesNotMatchRegularExpression('/java\s*script\s*:/i', html_entity_decode($out), $html);
            $this->assertStringNotContainsString('alert(1)', $out, $html);
        }
    }

    // acc2 + SEC06: elenco chiuso, tag non ammessi (iframe, style, svg, form...) via
    public function test_tags_outside_whitelist_are_removed(): void
    {
        $out = $this->saveAndGetBody('<p>base</p><iframe src="https://evil.test"></iframe><style>p{}</style><svg onload="x()"></svg><form action="/x"><input name="a"></form><object data="x"></object>');
        foreach (['<iframe', '<style', '<svg', '<form', '<input', '<object'] as $tag) {
            $this->assertStringNotContainsStringIgnoringCase($tag, $out);
        }
        $this->assertStringContainsString('base', $out);
    }

    // acc2: la stessa pulizia vale anche in modifica (update)
    public function test_script_and_on_attributes_are_removed_on_update(): void
    {
        $title = 'Titolo ch5 ' . uniqid();
        $this->store(['title' => $title])->assertSessionHasNoErrors();
        $article = Article::where('title', $title)->firstOrFail();

        $this->actingAs($this->writer)->put(route('articles.update', $article), [
            'title' => $title,
            'subtitle' => 'Sottotitolo ch5',
            'body' => '<p onclick="a()">nuovo testo</p><script>alert(9)</script><a href="javascript:alert(9)">x</a>',
            'category' => $this->category->id,
            'tags' => 'uno',
        ])->assertSessionHasNoErrors();

        $out = (string) $article->fresh()->body;
        $this->assertStringNotContainsStringIgnoringCase('<script', $out);
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $out);
        $this->assertStringNotContainsString('alert(9)', $out);
        $this->assertStringContainsString('nuovo testo', $out);
    }

    // acc3: articolo legittimo con formattazione resta identico
    public function test_legitimate_article_is_unchanged(): void
    {
        $html = '<h2>Titolo sezione</h2><h3>Sotto</h3>'
            . '<p>Testo <strong>forte</strong> e <em>enfasi</em> con <a href="https://example.com/pagina">un link</a>.<br>Riga nuova</p>'
            . '<ul><li>uno</li><li>due</li></ul><ol><li>primo</li><li>secondo</li></ol>'
            . '<blockquote>Citazione</blockquote>'
            . '<p><img src="https://example.com/foto.png" alt="foto"></p>';
        $out = $this->saveAndGetBody($html);
        $this->assertSame($this->norm($html), $this->norm($out));
    }

    // acc2/acc3: ogni tag dell'elenco ammesso sopravvive
    public function test_each_whitelisted_tag_is_kept(): void
    {
        $out = $this->saveAndGetBody('<p>a</p><br><strong>b</strong><em>c</em><ul><li>d</li></ul><ol><li>e</li></ol><a href="https://example.com">f</a><h2>g</h2><h3>h</h3><blockquote>i</blockquote><img src="https://example.com/x.png" alt="j">');
        foreach (['<p>', '<br', '<strong>', '<em>', '<ul>', '<ol>', '<li>', '<a ', '<h2>', '<h3>', '<blockquote>', '<img '] as $tag) {
            $this->assertStringContainsString($tag, $out, "manca $tag");
        }
    }

    // acc1: libreria di sanitizzazione aggiunta con composer
    public function test_sanitizer_library_is_required_in_composer(): void
    {
        $json = json_decode(file_get_contents(base_path('composer.json')), true);
        $this->assertArrayHasKey('mews/purifier', $json['require'] ?? []);
        $lock = file_get_contents(base_path('composer.lock'));
        $this->assertStringContainsString('"name": "mews/purifier"', $lock);
        $this->assertStringContainsString('"name": "ezyang/htmlpurifier"', $lock);
    }

    // acc4 + SEC09: composer audit senza vulnerabilita' high/critical
    public function test_composer_audit_has_no_high_or_critical(): void
    {
        $out = shell_exec('composer audit --locked --format=json --no-interaction 2>&1');
        $data = is_string($out) ? json_decode(substr($out, (int) strpos($out, '{')), true) : null;
        if (! is_array($data) || ! isset($data['advisories'])) {
            $this->markTestSkipped('composer audit non eseguibile (rete/composer assenti).');
        }
        $bad = [];
        foreach ($data['advisories'] as $pkg => $list) {
            foreach ($list as $adv) {
                if (in_array(strtolower($adv['severity'] ?? ''), ['high', 'critical'], true)) {
                    $bad[] = $pkg . ' ' . ($adv['advisoryId'] ?? '');
                }
            }
        }
        $this->assertSame([], $bad, 'Vulnerabilita high/critical: ' . implode(', ', $bad));
    }

    // robustezza: body vuoto -> errore di validazione, nessun articolo
    public function test_empty_body_is_rejected(): void
    {
        $title = 'Titolo ch5 ' . uniqid();
        $this->store(['title' => $title, 'body' => ''])->assertSessionHasErrors('body');
        $this->assertDatabaseMissing('articles', ['title' => $title]);
    }

    // robustezza: body di tipo sbagliato (array) -> errore chiaro, mai 500
    public function test_array_body_is_rejected_without_crash(): void
    {
        $title = 'Titolo ch5 ' . uniqid();
        $res = $this->store(['title' => $title, 'body' => ['<script>alert(1)</script>']]);
        $this->assertLessThan(500, $res->getStatusCode());
        $res->assertSessionHasErrors('body');
        $this->assertDatabaseMissing('articles', ['title' => $title]);
    }

    // robustezza: body fatto solo di HTML pericoloso -> mai salvato con script, nessun crash
    public function test_body_only_dangerous_html_never_stored_with_script(): void
    {
        $title = 'Titolo ch5 ' . uniqid();
        $res = $this->store(['title' => $title, 'body' => '<script>alert(1)</script><script>alert(2)</script>']);
        $this->assertLessThan(500, $res->getStatusCode());
        $article = Article::where('title', $title)->first();
        if ($article) {
            $this->assertStringNotContainsStringIgnoringCase('script', (string) $article->body);
            $this->assertStringNotContainsString('alert', (string) $article->body);
        } else {
            $res->assertSessionHasErrors('body');
        }
    }

    // robustezza: input molto grande con payload nascosto -> pulito, nessun crash
    public function test_very_large_body_is_sanitized(): void
    {
        $big = str_repeat('<p>riga di testo ordinaria</p>', 1500) . '<script>alert(1)</script>' . str_repeat('<p onclick="x()">fine</p>', 200);
        $out = $this->saveAndGetBody($big);
        $this->assertStringNotContainsStringIgnoringCase('<script', $out);
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $out);
        $this->assertStringContainsString('riga di testo ordinaria', $out);
    }

    // robustezza: HTML malformato/annidato -> output senza script, nessun crash
    public function test_malformed_html_is_neutralized(): void
    {
        $out = $this->saveAndGetBody('<p>aperto <strong>non chiuso <scr<script>ipt>alert(1)</scr</script>ipt><img src=x onerror=alert(1)//');
        $this->assertStringNotContainsStringIgnoringCase('<script', $out);
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $out);
    }

    // robustezza: la risposta non espone dati sensibili (es. email dell'autore) neppure con input ostile
    public function test_no_sensitive_data_in_response_on_hostile_input(): void
    {
        $res = $this->store(['body' => '<script>alert(1)</script><p>testo sufficiente</p>']);
        $this->assertStringNotContainsString($this->writer->email, (string) $res->getContent());
    }
}
