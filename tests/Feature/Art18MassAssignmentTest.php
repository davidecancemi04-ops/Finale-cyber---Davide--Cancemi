<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * ART18 - CH6 mass assignment: $fillable corretto e solo dati validati (SEC07).
 */
class Art18MassAssignmentTest extends TestCase
{
    use DatabaseTransactions;

    private function payload(array $over = []): array
    {
        return array_merge([
            'name' => 'Nome Aggiornato',
            'email' => 'aggiornato.art18@example.test',
            'password' => 'PasswordSicura123',
            'password_confirmation' => 'PasswordSicura123',
        ], $over);
    }

    private function tampered(): array
    {
        return [
            'is_admin' => 1,
            'is_revisor' => 1,
            'is_writer' => 1,
            'role' => 'admin',
            'id' => 9999,
        ];
    }

    // acc1: $fillable di User contiene solo name, email, password
    public function test_user_fillable_contains_only_name_email_password(): void
    {
        $fillable = (new User())->getFillable();
        sort($fillable);
        $this->assertSame(['email', 'name', 'password'], $fillable);
    }

    // acc1 (modello): fill() ignora i campi ruolo
    public function test_user_fill_ignores_role_fields(): void
    {
        $user = new User();
        $user->fill(['name' => 'X', 'is_admin' => 1, 'is_revisor' => 1, 'is_writer' => 1]);
        $this->assertNull($user->is_admin);
        $this->assertNull($user->is_revisor);
        $this->assertNull($user->is_writer);
    }

    // acc2 + acc3 + SEC07: campi extra manomessi non cambiano ruoli e id; i campi legittimi si aggiornano
    public function test_patch_profile_with_extra_fields_keeps_roles_and_updates_legit_fields(): void
    {
        $user = User::factory()->create();
        $id = $user->id;

        $this->actingAs($user)->patch('/profile', $this->payload($this->tampered()))
            ->assertSessionHasNoErrors();

        $fresh = User::find($id);
        $this->assertNotNull($fresh, 'id invariato: utente ancora presente');
        $this->assertNull(User::find(9999));
        $this->assertFalse((bool) $fresh->is_admin, 'is_admin deve restare a 0');
        $this->assertFalse((bool) $fresh->is_revisor, 'is_revisor deve restare a 0');
        $this->assertFalse((bool) $fresh->is_writer, 'is_writer deve restare a 0');
        $this->assertSame('Nome Aggiornato', $fresh->name);
        $this->assertSame('aggiornato.art18@example.test', $fresh->email);
        $this->assertTrue(Hash::check('PasswordSicura123', $fresh->password));
    }

    // acc3: ogni singolo campo extra viene ignorato
    public function test_each_single_extra_field_is_ignored(): void
    {
        foreach (['is_admin', 'is_revisor', 'is_writer'] as $field) {
            $user = User::factory()->create();
            $this->actingAs($user)->patch('/profile', $this->payload([$field => 1]));
            $this->assertFalse((bool) User::find($user->id)->{$field}, "$field non deve cambiare");
        }
    }

    // acc3: role=admin e id non modificano l'utente
    public function test_role_and_id_extra_fields_do_not_change_user(): void
    {
        $user = User::factory()->create();
        $id = $user->id;
        $this->actingAs($user)->patch('/profile', $this->payload(['role' => 'admin', 'id' => 9999]));
        $this->assertNotNull(User::find($id));
        $this->assertNull(User::find(9999));
        $this->assertFalse((bool) User::find($id)->is_admin);
    }

    // acc4: i tre campi legittimi si aggiornano davvero
    public function test_legitimate_fields_update(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->patch('/profile', $this->payload())
            ->assertSessionHasNoErrors()->assertRedirect();
        $fresh = $user->fresh();
        $this->assertSame('Nome Aggiornato', $fresh->name);
        $this->assertSame('aggiornato.art18@example.test', $fresh->email);
        $this->assertTrue(Hash::check('PasswordSicura123', $fresh->password));
    }

    // acc4: password vuota non viene modificata, nome ed email si aggiornano
    public function test_empty_password_keeps_old_password(): void
    {
        $user = User::factory()->create();
        $old = $user->password;
        $this->actingAs($user)->patch('/profile', $this->payload(['password' => '', 'password_confirmation' => '']));
        $fresh = $user->fresh();
        $this->assertSame($old, $fresh->password);
        $this->assertSame('Nome Aggiornato', $fresh->name);
    }

    // acc5: la registrazione continua a funzionare e non assegna ruoli
    public function test_registration_still_works_without_roles(): void
    {
        $this->post('/register', [
            'name' => 'Nuovo Utente',
            'email' => 'registrato.art18@example.test',
            'password' => 'PasswordSicura123',
            'password_confirmation' => 'PasswordSicura123',
            'is_admin' => 1,
        ]);
        $u = User::where('email', 'registrato.art18@example.test')->first();
        $this->assertNotNull($u);
        $this->assertSame('Nuovo Utente', $u->name);
        $this->assertFalse((bool) $u->is_admin);
    }

    // acc5: il login continua a funzionare
    public function test_login_still_works(): void
    {
        $user = User::factory()->create(['password' => Hash::make('PasswordSicura123')]);
        $this->post('/login', ['email' => $user->email, 'password' => 'PasswordSicura123']);
        $this->assertAuthenticatedAs($user);
    }

    // SEC07: il profilo modifica solo name, email, password (utente non autenticato non puo' farlo)
    public function test_sec07_guest_cannot_patch_profile(): void
    {
        $this->patch('/profile', $this->payload($this->tampered()))->assertRedirect();
        $this->assertGuest();
    }
}
