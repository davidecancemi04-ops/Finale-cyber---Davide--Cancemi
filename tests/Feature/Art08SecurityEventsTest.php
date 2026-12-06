<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Art08SecurityEventsTest extends TestCase
{
    use DatabaseTransactions;

    private const HOST = 'internal.admin:8000';
    private const PWD = 'SuperSegreta123!';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'art08_' . uniqid();
        mkdir($this->dir);
        config(['logging.channels.security.path' => $this->dir . DIRECTORY_SEPARATOR . 'security.log']);
        Log::forgetChannel('security');
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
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

    /** Righe del canale security che contengono il nome evento. */
    private function lines(string $event): array
    {
        return array_values(array_filter(
            preg_split('/\R/', $this->content()),
            fn ($l) => str_contains($l, $event)
        ));
    }

    private function assertEventLine(string $event, array $ids): string
    {
        $lines = $this->lines($event);
        $this->assertNotEmpty($lines, "nessuna riga '$event' nel canale security");
        $line = $lines[0];
        foreach ($ids as $key => $val) {
            $this->assertMatchesRegularExpression('/"' . $key . '"\s*:\s*"?' . preg_quote((string) $val, '/') . '"?[,}\s]/', $line, "$event: manca $key=$val");
        }
        return $line;
    }

    private function makeUser(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'is_admin' => false, 'is_revisor' => false, 'is_writer' => false,
            'password' => Hash::make(self::PWD),
        ], $attrs));
    }

    private function makeCategory(): Category
    {
        return Category::create(['name' => 'cat_' . uniqid()]);
    }

    private function makeArticle(User $u): Article
    {
        return Article::create([
            'title' => 'Titolo ' . uniqid(), 'subtitle' => 'Sottotitolo', 'body' => 'Corpo articolo lungo',
            'image' => 'public/images/x.jpg', 'user_id' => $u->id, 'category_id' => $this->makeCategory()->id,
            'slug' => 'slug-' . uniqid(),
        ]);
    }

    private function articlePayload(Category $c, string $title): array
    {
        return [
            'title' => $title, 'subtitle' => 'Sottotitolo ok', 'body' => 'Corpo articolo abbastanza lungo',
            'category' => $c->id, 'tags' => 'uno, due',
        ];
    }

    // acc: login riuscito (user_id)
    public function test_login_success_is_logged_with_user_id(): void
    {
        $u = $this->makeUser();
        $this->post('/login', ['email' => $u->email, 'password' => self::PWD]);
        $this->assertEventLine('auth.login', ['user_id' => $u->id]);
        $this->assertSame([], $this->lines('auth.login_failed'));
    }

    // acc: login fallito (email tentata), SEC03: mai la password
    public function test_login_failed_is_logged_without_password(): void
    {
        $email = 'nobody' . uniqid() . '@example.com';
        $this->post('/login', ['email' => $email, 'password' => self::PWD]);
        $line = $this->assertEventLine('auth.login_failed', []);
        $this->assertStringContainsString($email, $line);
        $this->assertStringNotContainsString(self::PWD, $this->content());
        $this->assertSame([], $this->lines('auth.login"'));
    }

    // acc: registrazione (id nuovo utente), SEC03: password e conferma assenti
    public function test_register_is_logged_without_password(): void
    {
        $email = 'new' . uniqid() . '@example.com';
        $this->post('/register', [
            'name' => 'Nuovo', 'email' => $email,
            'password' => self::PWD, 'password_confirmation' => self::PWD,
        ]);
        $user = User::where('email', $email)->first();
        $this->assertNotNull($user, 'utente non registrato');
        $this->assertEventLine('auth.register', ['user_id' => $user->id]);
        $this->assertStringNotContainsString(self::PWD, $this->content());
    }

    // limite: registrazione non valida (email duplicata) non logga auth.register
    public function test_invalid_register_not_logged_as_register(): void
    {
        $u = $this->makeUser();
        $this->post('/register', [
            'name' => 'X', 'email' => $u->email,
            'password' => self::PWD, 'password_confirmation' => self::PWD,
        ]);
        $this->assertSame([], $this->lines('auth.register'));
        $this->assertStringNotContainsString(self::PWD, $this->content());
    }

    // acc: logout (user_id)
    public function test_logout_is_logged_with_user_id(): void
    {
        $u = $this->makeUser();
        $this->actingAs($u)->post('/logout');
        $this->assertEventLine('auth.logout', ['user_id' => $u->id]);
    }

    // acc: creazione articolo (actor_id, article_id)
    public function test_article_created_is_logged(): void
    {
        Storage::fake('local');
        $w = $this->makeUser(['is_writer' => true]);
        $c = $this->makeCategory();
        $title = 'Articolo nuovo ' . uniqid();
        $this->actingAs($w)->post('/articles/store', $this->articlePayload($c, $title) + [
            'image' => UploadedFile::fake()->createWithContent('a.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==')),
        ]);
        $a = Article::where('title', $title)->first();
        $this->assertNotNull($a, 'articolo non creato');
        $this->assertEventLine('article.created', ['actor_id' => $w->id, 'article_id' => $a->id]);
    }

    // limite: creazione con validazione fallita non logga article.created
    public function test_article_create_invalid_not_logged(): void
    {
        $w = $this->makeUser(['is_writer' => true]);
        $this->actingAs($w)->post('/articles/store', ['title' => 'x']);
        $this->assertSame([], $this->lines('article.created'));
    }

    // acc: modifica articolo
    public function test_article_updated_is_logged(): void
    {
        $w = $this->makeUser(['is_writer' => true]);
        $a = $this->makeArticle($w);
        $this->actingAs($w)->put("/articles/update/{$a->slug}", $this->articlePayload($this->makeCategory(), 'Titolo modificato ' . uniqid()));
        $this->assertEventLine('article.updated', ['actor_id' => $w->id, 'article_id' => $a->id]);
    }

    // acc: eliminazione articolo
    public function test_article_deleted_is_logged(): void
    {
        $w = $this->makeUser(['is_writer' => true]);
        $a = $this->makeArticle($w);
        $this->actingAs($w)->delete("/articles/destroy/{$a->slug}");
        $this->assertEventLine('article.deleted', ['actor_id' => $w->id, 'article_id' => $a->id]);
    }

    // limite: eliminazione di articolo inesistente -> 404, nessuna riga false
    public function test_delete_unknown_article_not_logged(): void
    {
        $w = $this->makeUser(['is_writer' => true]);
        $this->actingAs($w)->delete('/articles/destroy/99999999')->assertStatus(404);
        $this->assertSame([], $this->lines('article.deleted'));
    }

    // acc: cambio ruolo (actor_id, target_id, role)
    public function test_role_changed_is_logged_for_each_role(): void
    {
        $admin = $this->makeUser(['is_admin' => true]);
        foreach (['admin' => 'set-admin', 'revisor' => 'set-revisor', 'writer' => 'set-writer'] as $role => $path) {
            Log::forgetChannel('security');
            foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') as $f) {
                unlink($f);
            }
            $target = $this->makeUser();
            $this->actingAs($admin)->patch("http://" . self::HOST . "/admin/{$target->id}/{$path}");
            $this->assertEventLine('role.changed', ['actor_id' => $admin->id, 'target_id' => $target->id, 'role' => $role]);
        }
    }

    // limite: utente target inesistente -> nessun role.changed
    public function test_role_change_unknown_target_not_logged(): void
    {
        $admin = $this->makeUser(['is_admin' => true]);
        $this->actingAs($admin)->patch("http://" . self::HOST . "/admin/99999999/set-admin")->assertStatus(404);
        $this->assertSame([], $this->lines('role.changed'));
    }

    // acc: accesso negato area admin (utente non admin) con user_id e rotta
    public function test_access_denied_admin_logged_with_user_id_and_route(): void
    {
        $u = $this->makeUser(['is_writer' => true]);
        $this->actingAs($u)->get("http://" . self::HOST . "/admin/dashboard");
        $line = $this->assertEventLine('access.denied', ['user_id' => $u->id, 'area' => 'admin']);
        $this->assertStringContainsString('admin/dashboard', $line);
    }

    // acc: accesso negato area admin da anonimo -> user_id null
    public function test_access_denied_admin_anonymous_has_null_user_id(): void
    {
        $this->get("http://" . self::HOST . "/admin/dashboard");
        $line = $this->assertEventLine('access.denied', ['area' => 'admin']);
        $this->assertMatchesRegularExpression('/"user_id"\s*:\s*null/', $line);
    }

    // acc: accesso negato area revisor
    public function test_access_denied_revisor_logged(): void
    {
        $u = $this->makeUser();
        $this->actingAs($u)->get('/revisor/dashboard');
        $line = $this->assertEventLine('access.denied', ['user_id' => $u->id, 'area' => 'revisor']);
        $this->assertStringContainsString('revisor/dashboard', $line);
    }

    // acc: accesso negato area writer
    public function test_access_denied_writer_logged(): void
    {
        $u = $this->makeUser();
        $this->actingAs($u)->get('/writer/dashboard');
        $line = $this->assertEventLine('access.denied', ['user_id' => $u->id, 'area' => 'writer']);
        $this->assertStringContainsString('writer/dashboard', $line);
    }

    // limite: accesso consentito non produce access.denied
    public function test_authorized_access_not_logged_as_denied(): void
    {
        $u = $this->makeUser(['is_writer' => true]);
        $this->actingAs($u)->get('/writer/dashboard');
        $this->assertSame([], $this->lines('access.denied'));
    }

    // SEC03 + isolamento: nessuna riga di sicurezza in laravel.log
    public function test_security_events_not_in_laravel_log(): void
    {
        $file = storage_path('logs/laravel.log');
        $before = file_exists($file) ? filesize($file) : 0;
        $u = $this->makeUser();
        $this->post('/login', ['email' => $u->email, 'password' => self::PWD]);
        $this->post('/login', ['email' => 'x' . uniqid() . '@e.com', 'password' => self::PWD]);
        $this->actingAs($u)->post('/logout');
        clearstatcache();
        $after = file_exists($file) ? filesize($file) : 0;
        $this->assertSame($before, $after, 'eventi di sicurezza scritti su laravel.log');
        $this->assertNotEmpty($this->lines('auth.'), 'nessun evento nel canale security');
    }

    // robustezza: log injection via email del login fallito -> una sola riga
    public function test_login_failed_log_injection_single_line(): void
    {
        $email = "evil@example.com\n[2026-01-01] fake";
        $this->post('/login', ['email' => $email, 'password' => self::PWD]);
        $lines = array_filter(preg_split('/\R/', trim($this->content())));
        $this->assertNotEmpty($lines, 'nessun evento loggato');
        $this->assertCount(1, $lines, 'log injection: righe false nel file security');
        $this->assertStringNotContainsString(self::PWD, $this->content());
    }

    // robustezza: login con email vuota/non stringa non crasha e non logga la password
    public function test_login_failed_with_empty_or_array_email_no_crash(): void
    {
        $r1 = $this->post('/login', ['email' => '', 'password' => self::PWD]);
        $r2 = $this->post('/login', ['email' => ['a'], 'password' => self::PWD]);
        $this->assertLessThan(500, $r1->getStatusCode());
        $this->assertLessThan(500, $r2->getStatusCode());
        $this->assertStringNotContainsString(self::PWD, $this->content());
    }
}
