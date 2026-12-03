<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class Art05CsrfRoleChangeTest extends TestCase
{
    use DatabaseTransactions;

    private const HOST = 'internal.admin:8000';

    private const ROLES = [
        'set-admin' => ['is_admin', 'admin.setAdmin'],
        'set-revisor' => ['is_revisor', 'admin.setRevisor'],
        'set-writer' => ['is_writer', 'admin.setWriter'],
    ];

    private function makeUser(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'is_admin' => false, 'is_revisor' => false, 'is_writer' => false,
        ], $attrs));
    }

    private function enableCsrf(): void
    {
        // VerifyCsrfToken e' saltato quando env == testing: lo riattiviamo.
        $this->app['env'] = 'local';
    }

    // acc1: GET -> 405
    public function test_get_on_role_routes_is_405(): void
    {
        $admin = $this->makeUser(['is_admin' => true]);
        $target = $this->makeUser();
        foreach (array_keys(self::ROLES) as $path) {
            $this->actingAs($admin)->withHeaders(['Host' => self::HOST])
                ->get("http://" . self::HOST . "/admin/{$target->id}/{$path}")
                ->assertStatus(405);
        }
        $this->assertFalse((bool) $target->fresh()->is_admin);
    }

    // acc2 + SEC02: PATCH senza token CSRF -> 419, ruolo invariato
    public function test_patch_without_csrf_token_is_419(): void
    {
        $this->enableCsrf();
        $admin = $this->makeUser(['is_admin' => true]);
        $target = $this->makeUser();
        foreach (self::ROLES as $path => [$col]) {
            $this->actingAs($admin)
                ->patch("http://" . self::HOST . "/admin/{$target->id}/{$path}")
                ->assertStatus(419);
            $this->assertFalse((bool) $target->fresh()->$col);
        }
    }

    // acc3: non admin -> negato dal middleware 'admin' (redirect 302, NON 403 del contratto), ruolo invariato
    // NOTA: UserIsAdmin fa redirect a homepage con alert 'Not Authorized'.
    public function test_patch_by_non_admin_is_denied(): void
    {
        $this->enableCsrf();
        $user = $this->makeUser(['is_writer' => true]);
        $target = $this->makeUser();
        foreach (self::ROLES as $path => [$col]) {
            $this->actingAs($user)->withSession(['_token' => 'tok'])
                ->patch("http://" . self::HOST . "/admin/{$target->id}/{$path}", ['_token' => 'tok'])
                ->assertRedirect(route('homepage'));
            $this->assertFalse((bool) $target->fresh()->$col);
        }
    }

    // acc4: admin con token valido -> ruolo cambiato
    public function test_patch_by_admin_with_csrf_changes_role(): void
    {
        $this->enableCsrf();
        $admin = $this->makeUser(['is_admin' => true]);
        foreach (self::ROLES as $path => [$col]) {
            $target = $this->makeUser();
            $this->actingAs($admin)->withSession(['_token' => 'tok'])
                ->patch("http://" . self::HOST . "/admin/{$target->id}/{$path}", ['_token' => 'tok'])
                ->assertStatus(302);
            $this->assertTrue((bool) $target->fresh()->$col);
        }
    }

    // robustezza: utente inesistente -> 404, nessun dato sensibile
    public function test_patch_unknown_user_is_404(): void
    {
        $this->enableCsrf();
        $admin = $this->makeUser(['is_admin' => true]);
        $res = $this->actingAs($admin)->withSession(['_token' => 'tok'])
            ->patch("http://" . self::HOST . "/admin/99999999/set-admin", ['_token' => 'tok']);
        $res->assertStatus(404);
        $this->assertStringNotContainsString($admin->email, $res->getContent());
    }

    // acc5: viste con form PATCH + @csrf, nessun link GET
    public function test_view_uses_patch_forms_not_links(): void
    {
        $src = file_get_contents(resource_path('views/components/requests-table.blade.php'));
        $this->assertDoesNotMatchRegularExpression('/<a\s+href="\{\{\s*route\(\'admin\.set/', $src);
        $this->assertStringNotContainsString('{{-- <form', $src);
        foreach (['setAdmin', 'setRevisor', 'setWriter'] as $r) {
            $this->assertStringContainsString("route('admin.$r', \$user)", $src);
        }
        $this->assertSame(3, substr_count($src, "@method('PATCH')"));
        $this->assertSame(3, substr_count($src, '@csrf'));
    }

    // acc6: same_site non peggiorato (lax/strict) e annotato in docs
    public function test_same_site_not_none_and_documented(): void
    {
        $this->assertContains(config('session.same_site'), ['lax', 'strict']);
        $this->assertStringContainsString('same_site', file_get_contents(base_path('docs/challenges/ch2-csrf-get.md')));
    }
}
