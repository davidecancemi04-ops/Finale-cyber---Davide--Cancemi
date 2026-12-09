<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * ART25 - Bonus 5: ArticlePolicy (SEC11, accesso negato 403).
 */
class Art25ArticlePolicyTest extends TestCase
{
    use DatabaseTransactions;

    private function user(bool $writer = false, bool $revisor = false, bool $admin = false): User
    {
        $u = User::factory()->create();
        $u->forceFill(['is_writer' => $writer, 'is_revisor' => $revisor, 'is_admin' => $admin])->save();
        return $u->fresh();
    }

    private function writer(): User { return $this->user(true); }
    private function revisor(): User { return $this->user(false, true); }
    private function admin(): User { return $this->user(false, false, true); }
    private function superAdmin(): User { return $this->user(true, true, true); }

    private function article(User $owner, ?bool $accepted = null): Article
    {
        $cat = Category::create(['name' => 'Cat ' . uniqid()]);
        $a = Article::create([
            'title' => 'Titolo originale ' . uniqid(),
            'subtitle' => 'Sottotitolo originale',
            'body' => 'Corpo originale abbastanza lungo',
            'image' => 'public/images/x.jpg',
            'user_id' => $owner->id,
            'category_id' => $cat->id,
            'slug' => 'slug-' . uniqid(),
        ]);
        $a->is_accepted = $accepted;
        $a->save();
        return $a->fresh();
    }

    private function payload(Article $a): array
    {
        return [
            'title' => 'Titolo modificato ' . uniqid(),
            'subtitle' => 'Sottotitolo modificato',
            'body' => 'Corpo modificato abbastanza lungo',
            'category' => $a->category_id,
            'tags' => 'uno, due',
        ];
    }

    // acc1: policy registrata
    public function test_article_policy_is_registered(): void
    {
        $this->assertInstanceOf(\App\Policies\ArticlePolicy::class, Gate::getPolicyFor(Article::class));
    }

    // acc2: writer proprietario
    public function test_owner_writer_can_update_and_delete_via_policy(): void
    {
        $w = $this->writer();
        $a = $this->article($w);
        $this->assertTrue($w->can('update', $a));
        $this->assertTrue($w->can('delete', $a));
    }

    public function test_owner_writer_can_update_via_http(): void
    {
        $w = $this->writer();
        $a = $this->article($w);
        $p = $this->payload($a);
        $this->actingAs($w)->put(route('articles.update', $a), $p)->assertRedirect();
        $this->assertSame($p['title'], $a->fresh()->title);
    }

    public function test_owner_writer_can_edit_and_delete_via_http(): void
    {
        $w = $this->writer();
        $a = $this->article($w);
        $this->actingAs($w)->get(route('articles.edit', $a))->assertOk();
        $this->actingAs($w)->delete(route('articles.destroy', $a))->assertRedirect();
        $this->assertDatabaseMissing('articles', ['id' => $a->id]);
    }

    // acc2 + SEC11: writer non proprietario => 403
    public function test_non_owner_writer_denied_via_policy(): void
    {
        $a = $this->article($this->writer());
        $other = $this->writer();
        $this->assertFalse($other->can('update', $a));
        $this->assertFalse($other->can('delete', $a));
    }

    public function test_non_owner_writer_update_is_403_and_article_unchanged(): void
    {
        $a = $this->article($this->writer());
        $this->actingAs($this->writer())->put(route('articles.update', $a), $this->payload($a))->assertForbidden();
        $this->assertSame($a->title, $a->fresh()->title);
    }

    public function test_non_owner_writer_delete_is_403_and_article_kept(): void
    {
        $a = $this->article($this->writer());
        $this->actingAs($this->writer())->delete(route('articles.destroy', $a))->assertForbidden();
        $this->assertDatabaseHas('articles', ['id' => $a->id]);
    }

    public function test_non_owner_writer_edit_is_403_not_redirect(): void
    {
        $a = $this->article($this->writer());
        $this->actingAs($this->writer())->get(route('articles.edit', $a))->assertForbidden();
    }

    // acc3: solo revisor approva/rifiuta
    public function test_review_ability_only_for_revisor(): void
    {
        $a = $this->article($this->writer());
        $this->assertTrue($this->revisor()->can('review', $a));
        $this->assertFalse($this->writer()->can('review', $a));
        $this->assertFalse($this->admin()->can('review', $a));
    }

    public function test_revisor_can_accept_reject_undo(): void
    {
        $r = $this->revisor();
        $a = $this->article($this->writer());
        $this->actingAs($r)->post(route('revisor.acceptArticle', $a))->assertRedirect();
        $this->assertTrue((bool) $a->fresh()->is_accepted);
        $this->actingAs($r)->post(route('revisor.rejectArticle', $a))->assertRedirect();
        $this->assertFalse($a->fresh()->is_accepted === null ? true : (bool) $a->fresh()->is_accepted);
        $this->actingAs($r)->post(route('revisor.undoArticle', $a))->assertRedirect();
        $this->assertNull($a->fresh()->is_accepted);
    }

    public function test_writer_without_revisor_role_cannot_review_via_http(): void
    {
        $a = $this->article($this->writer());
        foreach (['accept', 'reject', 'undo'] as $act) {
            $res = $this->actingAs($this->writer())->post(route("revisor.{$act}Article", $a));
            $this->assertContains($res->getStatusCode(), [302, 403]);
        }
        $this->assertNull($a->fresh()->is_accepted);
    }

    // acc4: admin semplice non scrive ne' revisiona
    public function test_plain_admin_cannot_write_or_review(): void
    {
        $adm = $this->admin();
        $a = $this->article($this->writer());
        $this->assertFalse($adm->can('update', $a));
        $this->assertFalse($adm->can('delete', $a));
        $this->assertFalse($adm->can('review', $a));
    }

    public function test_plain_admin_blocked_by_middleware_over_http(): void
    {
        $adm = $this->admin();
        $a = $this->article($this->writer());
        $this->actingAs($adm)->put(route('articles.update', $a), $this->payload($a))->assertRedirect();
        $this->actingAs($adm)->delete(route('articles.destroy', $a))->assertRedirect();
        $this->actingAs($adm)->post(route('revisor.acceptArticle', $a))->assertRedirect();
        $this->assertDatabaseHas('articles', ['id' => $a->id, 'title' => $a->title]);
        $this->assertNull($a->fresh()->is_accepted);
    }

    // acc5: superadmin puo' tutto
    public function test_super_admin_method_and_abilities(): void
    {
        $s = $this->superAdmin();
        $this->assertTrue($s->isSuperAdmin());
        $this->assertFalse($this->admin()->isSuperAdmin());
        $a = $this->article($this->writer());
        $this->assertTrue($s->can('update', $a));
        $this->assertTrue($s->can('delete', $a));
        $this->assertTrue($s->can('review', $a));
    }

    public function test_super_admin_can_update_and_delete_others_article_via_http(): void
    {
        $s = $this->superAdmin();
        $a = $this->article($this->writer());
        $p = $this->payload($a);
        $this->actingAs($s)->put(route('articles.update', $a), $p)->assertRedirect();
        $this->assertSame($p['title'], $a->fresh()->title);
        $this->actingAs($s)->delete(route('articles.destroy', $a->fresh()))->assertRedirect();
        $this->assertDatabaseMissing('articles', ['id' => $a->id]);
    }

    public function test_super_admin_can_accept_and_reject(): void
    {
        $s = $this->superAdmin();
        $a = $this->article($this->writer());
        $this->actingAs($s)->post(route('revisor.acceptArticle', $a))->assertRedirect();
        $this->assertTrue((bool) $a->fresh()->is_accepted);
        $this->actingAs($s)->post(route('revisor.rejectArticle', $a))->assertRedirect();
        $this->assertFalse((bool) $a->fresh()->is_accepted);
    }

    // casi limite / robustezza
    public function test_unknown_slug_is_404(): void
    {
        $w = $this->writer();
        $this->actingAs($w)->get('/articles/edit/slug-inesistente')->assertNotFound();
        $this->actingAs($w)->delete('/articles/destroy/slug-inesistente')->assertNotFound();
    }

    public function test_guest_cannot_modify(): void
    {
        $a = $this->article($this->writer());
        $this->delete(route('articles.destroy', $a))->assertRedirect();
        $this->assertDatabaseHas('articles', ['id' => $a->id]);
    }

    public function test_user_without_roles_has_no_abilities(): void
    {
        $u = $this->user();
        $a = $this->article($this->writer());
        $this->assertFalse($u->can('update', $a));
        $this->assertFalse($u->can('delete', $a));
        $this->assertFalse($u->can('review', $a));
    }

    // checklist: nessun dato sensibile nel 403
    public function test_403_response_does_not_leak_data(): void
    {
        $owner = $this->writer();
        $a = $this->article($owner);
        $res = $this->actingAs($this->writer())->get(route('articles.edit', $a));
        $res->assertForbidden();
        $this->assertStringNotContainsString($owner->email, $res->getContent());
        $this->assertStringNotContainsString($a->body, $res->getContent());
    }
}
