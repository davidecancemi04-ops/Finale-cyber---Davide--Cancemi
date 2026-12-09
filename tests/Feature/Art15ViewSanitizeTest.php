<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * ART15 - CH5: sanitizzazione alla visualizzazione (SEC06).
 * Gli articoli sono inseriti direttamente nel DB (bypass del controller/ART14).
 */
class Art15ViewSanitizeTest extends TestCase
{
    use DatabaseTransactions;

    private const EVIL_BODY = '<p>Testo benigno ch5</p><script>alert(1)</script>'
        . '<img src=x onerror=alert(1)>'
        . '<a href="javascript:alert(1)">link benigno ch5</a>';

    private User $author;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'null']);
        $this->author = User::factory()->create(['is_writer' => true]);
        $this->category = Category::create(['name' => 'ch5v-' . uniqid()]);
    }

    private function makeArticle(array $over = []): Article
    {
        $u = uniqid();
        return Article::create(array_merge([
            'title' => "Titolo ch5v $u",
            'subtitle' => "Sottotitolo ch5v $u",
            'body' => self::EVIL_BODY,
            'image' => 'public/images/x.png',
            'user_id' => $this->author->id,
            'category_id' => $this->category->id,
            'is_accepted' => true,
            'slug' => "titolo-ch5v-$u",
        ], $over));
    }

    /** Porzione di pagina dedicata al contenuto dell'articolo (il layout ha script legittimi). */
    private function articleRegion(string $html): string
    {
        $start = strpos($html, '<hr>');
        $end = strpos($html, 'Go to article list');
        $this->assertNotFalse($start, 'marker <hr> non trovato nella vista');
        $this->assertNotFalse($end, 'marker fine articolo non trovato nella vista');
        return substr($html, $start, $end - $start);
    }

    // acc2 + SEC06: articolo con payload nel DB -> mostrato senza script/onerror/javascript:
    public function test_show_strips_script_onerror_and_javascript_url_from_db_body(): void
    {
        $article = $this->makeArticle();
        $res = $this->get(route('articles.show', $article))->assertOk();
        $html = $res->getContent();
        $region = $this->articleRegion($html);

        $this->assertStringNotContainsStringIgnoringCase('<script', $region);
        $this->assertStringNotContainsString('alert(1)', $html);
        $this->assertStringNotContainsStringIgnoringCase('onerror', $html);
        $this->assertStringNotContainsStringIgnoringCase('javascript:', $html);
        // contenuto benigno preservato
        $res->assertSee('Testo benigno ch5', false);
        $res->assertSee('link benigno ch5', false);
    }

    // acc2 + SEC06: varianti offuscate e on* su altri tag
    public function test_show_strips_obfuscated_payloads(): void
    {
        $article = $this->makeArticle(['body' => '<p onclick="alert(2)" onmouseover="x()">benigno ch5</p>'
            . '<a href="JaVaScRiPt:alert(3)">uno</a><a href="java&#115;cript:alert(4)">due</a>'
            . '<iframe src="https://evil.test"></iframe><svg onload="alert(5)"></svg>']);
        $html = $this->get(route('articles.show', $article))->assertOk()->getContent();
        $region = $this->articleRegion($html);

        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $region);
        $this->assertDoesNotMatchRegularExpression('/java\s*script\s*:/i', html_entity_decode($region));
        $this->assertStringNotContainsStringIgnoringCase('<iframe', $region);
        $this->assertStringNotContainsStringIgnoringCase('<svg', $region);
        $this->assertStringContainsString('benigno ch5', $region);
    }

    // acc2: la formattazione legittima sopravvive alla visualizzazione
    public function test_show_keeps_legitimate_formatting(): void
    {
        $article = $this->makeArticle(['body' => '<p>Testo <strong>forte</strong> con <a href="https://example.com/p">un link</a></p><ul><li>uno</li></ul>']);
        $region = $this->articleRegion($this->get(route('articles.show', $article))->assertOk()->getContent());
        $this->assertStringContainsString('<strong>forte</strong>', $region);
        $this->assertStringContainsString('href="https://example.com/p"', $region);
        $this->assertStringContainsString('<li>uno</li>', $region);
    }

    // acc1: nessun {!! !!} sulle viste che stampi dati senza passare dalla sanitizzazione
    public function test_no_raw_blade_output_without_sanitizer_in_views(): void
    {
        $offenders = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        foreach ($it as $f) {
            if (! $f->isFile() || ! str_ends_with($f->getFilename(), '.blade.php')) {
                continue;
            }
            preg_match_all('/\{!!(.*?)!!\}/s', file_get_contents($f->getPathname()), $m);
            foreach ($m[1] as $expr) {
                if (! preg_match('/purifier|sanitiz|clean/i', $expr)) {
                    $offenders[] = basename($f->getPathname()) . ': {!!' . trim($expr) . '!!}';
                }
            }
        }
        $this->assertSame([], $offenders, 'Output raw non sanitizzato: ' . implode('; ', $offenders));
    }

    // acc1: la vista show non stampa mai direttamente $article->body in modo raw
    public function test_show_view_does_not_print_body_raw(): void
    {
        $src = file_get_contents(resource_path('views/articles/show.blade.php'));
        $this->assertDoesNotMatchRegularExpression('/\{!!\s*\$article->body\s*!!\}/', $src);
    }

    // acc3 + SEC06: liste e anteprime fanno escape di titolo, sottotitolo, nome autore, tag, categoria
    public function test_lists_and_previews_escape_fields(): void
    {
        $xss = '<script>alert(1)</script>';
        $img = '<img src=x onerror=alert(1)>';
        $author = User::factory()->create(['name' => "Autore $img", 'is_writer' => true]);
        $cat = Category::create(['name' => "cat-$xss-" . uniqid()]);
        $article = $this->makeArticle([
            'title' => "Titolo $xss ch5l",
            'subtitle' => "Sub $img ch5l",
            'user_id' => $author->id,
            'category_id' => $cat->id,
        ]);
        $tag = Tag::create(['name' => "tag$xss" . uniqid()]);
        $article->tags()->attach($tag);

        foreach ([
            route('articles.index'),
            route('articles.byCategory', $cat),
            route('articles.byUser', $author),
        ] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('ch5l', $html, "articolo assente in $url");
            $this->assertStringNotContainsString($xss, $html, $url);
            $this->assertStringNotContainsString($img, $html, $url);
            $this->assertStringContainsString('&lt;script&gt;', $html, $url);
        }
    }

    // acc3: nelle liste il body non viene mai stampato grezzo
    public function test_lists_never_output_raw_body_payload(): void
    {
        $this->makeArticle();
        foreach ([
            route('articles.index'),
            route('articles.byCategory', $this->category),
            route('articles.byUser', $this->author),
        ] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('<script>alert(1)</script>', $html, $url);
            $this->assertStringNotContainsStringIgnoringCase('onerror', $html, $url);
            $this->assertStringNotContainsStringIgnoringCase('javascript:', $html, $url);
        }
    }

    // acc3: nessun {!! !!} nelle viste di liste e componenti (solo {{ }})
    public function test_list_views_use_escaped_output_only(): void
    {
        foreach (['articles/index', 'articles/by-category', 'articles/by-user', 'articles/search-index', 'components/article-card'] as $v) {
            $src = file_get_contents(resource_path("views/$v.blade.php"));
            $this->assertStringNotContainsString('{!!', $src, "$v usa output non escapato");
        }
    }

    // robustezza: body molto grande/malformato -> 200, nessuno script nella regione articolo
    public function test_show_survives_large_and_malformed_body(): void
    {
        $body = str_repeat('<p>riga ordinaria ch5</p>', 1500) . '<p>aperto <strong>x <scr<script>ipt>alert(1)</scr</script>ipt><img src=x onerror=alert(1)//';
        $article = $this->makeArticle(['body' => $body]);
        $res = $this->get(route('articles.show', $article));
        $this->assertLessThan(500, $res->getStatusCode());
        $region = $this->articleRegion($res->getContent());
        $this->assertStringNotContainsStringIgnoringCase('<script', $region);
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $region);
    }
}
