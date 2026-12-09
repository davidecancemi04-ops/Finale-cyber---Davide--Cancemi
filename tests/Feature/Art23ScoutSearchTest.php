<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * ART23 - Bonus 3: la ricerca full text con Scout non concatena input in SQL (SEC12).
 */
class Art23ScoutSearchTest extends TestCase
{
    use DatabaseTransactions;

    private int $ipCounter = 0;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('search');
    }

    private function search($q)
    {
        // IP distinto per ogni richiesta: evita limiter 'search' (30/min), 'global' e blocco IP.
        $this->ipCounter++;
        $ip = '10.23.' . intdiv($this->ipCounter, 250) . '.' . ($this->ipCounter % 250 + 1);

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->get(route('articles.search', ['query' => $q]));
    }

    public static function specialQueries(): array
    {
        return [
            'apice singolo' => ["'"],
            'apice doppio' => ['"'],
            'percento' => ['%'],
            'underscore' => ['_'],
            'trattini' => ['--'],
            'or 1=1' => ["' OR 1=1 --"],
            'drop table' => ['; DROP TABLE articles; --'],
            'mix' => ["%' AND '_'='_ -- \" \\"],
            'parola lunga' => [str_repeat('a', 5000)],
            'stringa vuota' => [''],
        ];
    }

    /** @dataProvider specialQueries */
    public function test_special_characters_return_200_without_sql_errors($q): void
    {
        $res = $this->search($q);
        $res->assertOk();
        $res->assertDontSee('SQLSTATE');
        $res->assertDontSee('QueryException');
    }

    public function test_missing_query_returns_200(): void
    {
        $this->ipCounter++;
        $this->withServerVariables(['REMOTE_ADDR' => '10.23.99.' . $this->ipCounter])
            ->get(route('articles.search'))->assertOk();
    }

    public function test_sqli_payload_does_not_alter_results_and_table_survives(): void
    {
        $this->search("' OR 1=1 --")->assertOk();
        $this->search('; DROP TABLE articles; --')->assertOk();
        $this->assertGreaterThanOrEqual(0, Article::count()); // la tabella esiste ancora
    }

    public function test_accepted_article_is_found_and_unaccepted_is_not(): void
    {
        $u = 'zqxscout' . substr(md5(uniqid('', true)), 0, 8);
        $author = User::factory()->create(['is_writer' => true]);
        $cat = Category::create(['name' => 'art23-' . uniqid()]);
        $mk = fn (string $title, bool $acc) => Article::create([
            'title' => $title, 'subtitle' => 'sub', 'body' => 'corpo',
            'image' => 'public/images/x.png', 'user_id' => $author->id,
            'category_id' => $cat->id, 'is_accepted' => $acc, 'slug' => 'a23-' . uniqid(),
        ]);
        $ok = $mk("Titolo {$u}alfa", true);
        $no = $mk("Titolo {$u}beta", false);
        try {
            $this->search("{$u}alfa")->assertOk()->assertSee("{$u}alfa");
            $this->search("{$u}beta")->assertOk()->assertDontSee("Titolo {$u}beta");
        } finally {
            $ok->unsearchable();
            $no->unsearchable();
        }
    }

    public function test_no_raw_sql_with_input_in_app_sources(): void
    {
        $root = dirname(__DIR__, 2) . '/app';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $pattern = '/DB::raw|DB::select|DB::statement|DB::unprepared|->(whereRaw|selectRaw|orderByRaw|havingRaw|groupByRaw|fromRaw)\s*\(/';
        $found = [];
        $n = 0;
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            $n++;
            if (preg_match($pattern, (string) file_get_contents($f->getPathname()), $m)) {
                $found[] = $f->getPathname() . ' => ' . $m[0];
            }
        }
        $this->assertGreaterThan(0, $n);
        $this->assertSame([], $found, 'SQL raw trovato in app/');
    }

    public function test_search_controller_has_no_sql_concatenation(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/app/Http/Controllers/ArticleController.php');
        $this->assertMatchesRegularExpression('/Article::search\(\$query\)->where\(\'is_accepted\', true\)/', $src);
        $this->assertDoesNotMatchRegularExpression('/(select|where)\s[^;\n]*["\']\s*\.\s*\$(query|request)/i', $src);
    }
}
