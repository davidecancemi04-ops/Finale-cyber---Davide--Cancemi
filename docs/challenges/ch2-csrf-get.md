# Challenge 2 - Operazioni critiche in GET (CSRF)

## Scenario

Le rotte che cambiano il ruolo di un utente (`set-admin`, `set-revisor`, `set-writer`) erano definite come GET. Una GET non dovrebbe mai modificare dati: parte con una semplice navigazione (link, redirect) e il browser allega da solo il cookie di sessione. Per questo un amministratore loggato poteva promuovere un utente a sua insaputa semplicemente visitando una pagina esterna.

## Attacco

Un attaccante prepara una pagina (o una mail) che richiama l'URL della rotta, ad esempio con un link o un redirect:

```html
<a href="http://cyber.blog:8000/admin/2/set-admin">Clicca qui per il premio</a>
```

Il browser dell'admin invia la richiesta con il suo cookie di sessione, il middleware admin la accetta e l'utente con id 2 diventa amministratore. Lo stato prima dell'attacco: l'utente e' `is_admin = false`.

Evidenze (prima della mitigazione): il valore nel database e l'attacco riuscito.

## Mitigazione

Le rotte passano da GET a PATCH (`routes/web.php`). Prima:

```php
Route::get('/admin/{user}/set-admin', [AdminController::class, 'setAdmin'])->name('admin.setAdmin');
Route::get('/admin/{user}/set-revisor', [AdminController::class, 'setRevisor'])->name('admin.setRevisor');
Route::get('/admin/{user}/set-writer', [AdminController::class, 'setWriter'])->name('admin.setWriter');
```

Dopo:

```php
Route::patch('/admin/{user}/set-admin', [AdminController::class, 'setAdmin'])->name('admin.setAdmin');
Route::patch('/admin/{user}/set-revisor', [AdminController::class, 'setRevisor'])->name('admin.setRevisor');
Route::patch('/admin/{user}/set-writer', [AdminController::class, 'setWriter'])->name('admin.setWriter');
```

Nella vista `resources/views/components/requests-table.blade.php` i link `<a>` sono sostituiti da form con token CSRF e method spoofing (stesso schema per revisor e writer):

```blade
<form action="{{route('admin.setAdmin', $user)}}" method="POST">
    @csrf
    @method('PATCH')
    <button type="submit" class="btn btn-secondary">Enable {{$role}}</button>
</form>
```

Una GET ora riceve 405 (metodo non ammesso); un PATCH senza token valido riceve 419 (il middleware CSRF di Laravel lo rifiuta).

### Nota same_site

L'attributo `same_site` del cookie di sessione (`config/session.php`, variabile `SESSION_SAME_SITE`, default `lax`) controlla quando il browser invia il cookie nelle richieste cross-site:

- `strict`: il cookie non parte mai da una navigazione proveniente da un altro sito, nemmeno cliccando un link. E' il piu' restrittivo, ma chi arriva da un link esterno risulta non loggato alla prima richiesta.
- `lax` (default di Laravel, valore usato qui): il cookie parte solo sulle navigazioni di primo livello con metodi sicuri come GET; non parte su `img`, `iframe`, `fetch` ne' su POST/PATCH cross-site. Per questo una rotta che modifica dati in GET resta attaccabile anche con lax, tramite link o redirect top-level.
- `none`: il cookie parte sempre, anche cross-site, e richiede l'attributo Secure. Il token CSRF resta l'unica difesa.

La difesa vera e' quindi usare un metodo non sicuro (PATCH) insieme al token CSRF; `same_site` e' solo difesa in profondita' e non e' stato peggiorato (resta lax).

## Verifica

Test automatici in `tests/Feature/Art05CsrfRoleChangeTest.php`: GET sulle tre rotte restituisce 405, PATCH senza token 419 con ruolo invariato, PATCH da admin con token cambia il ruolo, la vista usa form PATCH e non link.

Limiti e note:

- Un non admin non riceve 403: il middleware `UserIsAdmin` esistente fa un redirect 302.
- Il 419 nei test si ottiene forzando l'ambiente `local`, perche' il middleware CSRF di Laravel e' disattivato nei test unitari.

Esito manuale: la stessa URL aperta in GET ora risponde 405 (vedi evidenza sotto) e il ruolo non cambia.

## Evidenze

Prima: ruolo dell'utente nel database (`is_admin` falso).

![Ruolo nel database prima dell'attacco](../img/ch2-csrf-get/prima-ruolo-db.png)

Prima: l'attacco GET riesce e l'utente diventa amministratore.

![Attacco CSRF riuscito](../img/ch2-csrf-get/prima-attacco-riuscito.png)

Dopo: la stessa GET e' respinta con 405, metodo non supportato (solo PATCH).

![Attacco bloccato con 405](../img/ch2-csrf-get/dopo-attacco-405.png)
