<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * ART17 - CH6 pagina profilo (stato dimostrativo del corso).
 * Rotte GET /profile e PATCH /profile, solo per utente autenticato e solo sul proprio profilo.
 * NB: la protezione da mass assignment NON e' testata (vulnerabilita' volutamente documentata, solo locale).
 */
class Art17ProfileTest extends TestCase
{
    use DatabaseTransactions;

    private function validPayload(array $over = []): array
    {
        return array_merge([
            'name' => 'Nuovo Nome',
            'email' => 'nuovo.profilo@example.test',
            'password' => 'PasswordSicura123',
            'password_confirmation' => 'PasswordSicura123',
        ], $over);
    }

    // acc1: GET /profile mostra la vista con i dati dell'utente autenticato
    public function test_get_profile_shows_view_with_own_data(): void
    {
        $user = User::factory()->create(['name' => 'Mario Rossi', 'email' => 'mario.rossi@example.test']);
        $this->actingAs($user)->get('/profile')
            ->assertOk()
            ->assertSee('Mario Rossi')
            ->assertSee('mario.rossi@example.test')
            ->assertSee('name="name"', false)
            ->assertSee('name="email"', false)
            ->assertSee('name="password"', false);
    }

    // acc1 + SEC: la vista non espone l'hash della password
    public function test_get_profile_does_not_leak_password_hash(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/profile')
            ->assertOk()
            ->assertDontSee($user->password, false);
    }

    // acc2: PATCH /profile aggiorna nome, email e password dell'utente
    public function test_patch_profile_updates_name_email_password(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->patch('/profile', $this->validPayload())
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        $fresh = $user->fresh();
        $this->assertSame('Nuovo Nome', $fresh->name);
        $this->assertSame('nuovo.profilo@example.test', $fresh->email);
        $this->assertTrue(Hash::check('PasswordSicura123', $fresh->password));
        $this->assertNotSame('PasswordSicura123', $fresh->password);
    }

    // acc2 + stato UI successo: messaggio di conferma in italiano in sessione
    public function test_patch_profile_success_flashes_italian_message(): void
    {
        $user = User::factory()->create();
        $resp = $this->actingAs($user)->patch('/profile', $this->validPayload());
        $resp->assertSessionHas('status');
        $this->assertMatchesRegularExpression('/profilo|aggiornat/i', (string) session('status'));
    }

    // acc3: validazione nome (vuoto, mancante, troppo lungo, tipo sbagliato)
    public function test_name_validation(): void
    {
        $user = User::factory()->create(['name' => 'Originale']);
        $this->actingAs($user);
        foreach ([
            ['name' => ''],
            ['name' => null],
            ['name' => str_repeat('a', 256)],
            ['name' => ['array']],
        ] as $bad) {
            $this->patch('/profile', $this->validPayload($bad))->assertSessionHasErrors('name');
        }
        $this->patch('/profile', array_diff_key($this->validPayload(), ['name' => 1]))->assertSessionHasErrors('name');
        $this->assertSame('Originale', $user->fresh()->name);
    }

    // acc3: validazione email (vuota, formato errato, troppo lunga, tipo sbagliato)
    public function test_email_validation(): void
    {
        $user = User::factory()->create(['email' => 'originale@example.test']);
        $this->actingAs($user);
        foreach ([
            ['email' => ''],
            ['email' => null],
            ['email' => 'non-una-email'],
            ['email' => str_repeat('a', 250) . '@example.test'],
            ['email' => ['a@b.it']],
        ] as $bad) {
            $this->patch('/profile', $this->validPayload($bad))->assertSessionHasErrors('email');
        }
        $this->assertSame('originale@example.test', $user->fresh()->email);
    }

    // acc3: email gia' usata da un altro utente rifiutata; la propria email invariata e' ammessa
    public function test_email_must_be_unique_but_own_email_allowed(): void
    {
        $other = User::factory()->create(['email' => 'altro@example.test']);
        $user = User::factory()->create(['email' => 'mio@example.test']);
        $this->actingAs($user)
            ->patch('/profile', $this->validPayload(['email' => 'altro@example.test']))
            ->assertSessionHasErrors('email');
        $this->actingAs($user)
            ->patch('/profile', $this->validPayload(['email' => 'mio@example.test']))
            ->assertSessionHasNoErrors();
        $this->assertSame('altro@example.test', $other->fresh()->email);
    }

    // acc3: validazione password (troppo corta, tipo sbagliato, conferma diversa)
    public function test_password_validation(): void
    {
        $user = User::factory()->create();
        $old = $user->password;
        $this->actingAs($user);
        foreach ([
            ['password' => 'corta', 'password_confirmation' => 'corta'],
            ['password' => ['x', 'y']],
            ['password' => 'PasswordSicura123', 'password_confirmation' => 'Diversa123456'],
        ] as $bad) {
            $this->patch('/profile', $this->validPayload($bad))->assertSessionHasErrors('password');
        }
        $this->assertSame($old, $user->fresh()->password);
    }

    // robustezza: password vuota/null non provoca mai crash (302/422, mai 500)
    public function test_empty_password_never_crashes(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        foreach ([['password' => ''], ['password' => null]] as $over) {
            $status = $this->patch('/profile', $this->validPayload($over))->getStatusCode();
            $this->assertContains($status, [302, 422]);
        }
    }

    // robustezza: payload completamente vuoto -> errori di validazione, non crash
    public function test_empty_payload_returns_validation_errors(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->patch('/profile', [])
            ->assertSessionHasErrors(['name', 'email']);
    }

    // robustezza: messaggi di errore in italiano
    public function test_validation_messages_are_in_italian(): void
    {
        $user = User::factory()->create();
        $resp = $this->actingAs($user)->patch('/profile', $this->validPayload(['name' => '', 'email' => '']));
        $resp->assertSessionHasErrors(['name', 'email']);
        $errors = session('errors')->getBag('default');
        $this->assertDoesNotMatchRegularExpression('/\bfield\b|\bis required\b|\bmust be\b/i', $errors->first('name'));
        $this->assertDoesNotMatchRegularExpression('/\bfield\b|\bis required\b|\bmust be\b/i', $errors->first('email'));
    }

    // robustezza + SEC: errore di validazione non riflette password nei messaggi / nei vecchi input
    public function test_failed_validation_does_not_flash_password_back(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->patch('/profile', $this->validPayload(['name' => '', 'password' => 'SegretaDaNonRimandare1', 'password_confirmation' => 'SegretaDaNonRimandare1']))
            ->assertSessionHasErrors('name')
            ->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation');
    }

    // acc4: utente non autenticato -> redirect al login, nessuna modifica
    public function test_guest_cannot_view_or_update_profile(): void
    {
        $user = User::factory()->create(['name' => 'Intatto']);
        $this->get('/profile')->assertRedirect('/login');
        $this->patch('/profile', $this->validPayload())->assertRedirect('/login');
        $this->assertSame('Intatto', $user->fresh()->name);
    }

    // acc5 + SEC: l'aggiornamento riguarda solo il proprio profilo, anche con id altrui nell'input
    public function test_user_updates_only_own_profile(): void
    {
        $victim = User::factory()->create(['name' => 'Vittima', 'email' => 'vittima@example.test']);
        $me = User::factory()->create(['name' => 'Io', 'email' => 'io@example.test']);
        $this->actingAs($me)->patch('/profile', $this->validPayload(['id' => $victim->id, 'user_id' => $victim->id]));
        $this->assertSame('Vittima', $victim->fresh()->name);
        $this->assertSame('vittima@example.test', $victim->fresh()->email);
        $this->assertSame('Nuovo Nome', $me->fresh()->name);
    }

    // acc5: nessuna rotta per vedere/modificare il profilo di un altro utente per id
    public function test_no_route_to_access_other_user_profile(): void
    {
        $other = User::factory()->create();
        $me = User::factory()->create();
        $this->actingAs($me)->get("/profile/{$other->id}")->assertNotFound();
        $this->actingAs($me)->patch("/profile/{$other->id}", $this->validPayload())->assertStatus(404);
        $this->assertNotSame('Nuovo Nome', $other->fresh()->name);
    }

    // acc5: GET /profile mostra solo i dati dell'utente corrente, non quelli di altri
    public function test_get_profile_does_not_show_other_users_data(): void
    {
        $other = User::factory()->create(['email' => 'riservata.altrui@example.test']);
        $me = User::factory()->create();
        $this->actingAs($me)->get('/profile')
            ->assertOk()
            ->assertDontSee('riservata.altrui@example.test');
    }

    // rotte: metodi non ammessi su /profile -> 405
    public function test_profile_route_rejects_unsupported_methods(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->delete('/profile')->assertStatus(405);
    }

    // robustezza + SEC: nessun dato sensibile nel log in caso di errore di validazione
    public function test_validation_failure_does_not_log_password(): void
    {
        $user = User::factory()->create();
        $logFile = storage_path('logs/laravel.log');
        $before = file_exists($logFile) ? filesize($logFile) : 0;
        $this->actingAs($user)->patch('/profile', $this->validPayload(['email' => 'rotta', 'password' => 'LogNonDeveContenere99', 'password_confirmation' => 'LogNonDeveContenere99']));
        clearstatcache();
        $new = file_exists($logFile) ? substr((string) file_get_contents($logFile), $before) : '';
        $this->assertStringNotContainsString('LogNonDeveContenere99', $new);
    }
}
