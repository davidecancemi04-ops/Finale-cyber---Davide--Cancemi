# Challenge 6 - Mass assignment (fillable)

> Progetto didattico di cyber security, da eseguire solo in locale. Non inserire chiavi, token o dati sensibili nelle evidenze.

## Scenario
Il blog Laravel "The Aulab Post" ha una pagina profilo (`GET /profile`, `PATCH /profile`, rotte `profile.edit` e `profile.update` in `routes/web.php`, righe 64-65) con cui un utente autenticato modifica nome, email e password.

**Cos'è il mass assignment.** Eloquent permette di creare o aggiornare un modello passando un array di attributi (`$user->update($array)`, `User::create($array)`). Per evitare che l'utente scriva colonne che non deve toccare, il modello dichiara `$fillable`: l'elenco (lista bianca) delle colonne assegnabili in blocco. Gli attributi non presenti in `$fillable` vengono ignorati.

Prima della mitigazione la vulnerabilità aveva due cause che si sommavano:

- `app/Models/User.php` includeva in `$fillable` anche `is_admin`, `is_revisor` e `is_writer`, cioè i campi che definiscono i privilegi;
- `ProfileController::update` validava i campi, ma poi aggiornava il modello con l'intero input della richiesta (`$request->except('password_confirmation')`), non con i soli dati validati. La validazione non filtra i campi extra: un campo non previsto passa comunque.

Rischio: **OWASP A01 - Broken Access Control** (escalation di privilegi tramite mass assignment). Un utente semplice può aggiungere `is_admin=1` alla richiesta e diventare amministratore.

## Attacco
Eseguito in locale su `http://cyber.blog:8000`, con un utente senza privilegi.

1. Si verifica lo stato iniziale: il profilo mostra un utente normale - `prima-profilo-utente.png` - e nel database `is_admin` vale 0 - `prima-ruolo-db.png`.
2. Si invia il form del profilo con Burp Suite, intercettando la `PATCH /profile`. Ai campi legittimi si aggiunge un parametro in più, ad esempio `is_admin=1` (e analogamente `is_revisor=1`, `is_writer=1`) - `prima-attacco-burp.png`.
3. Il server accetta la richiesta: `$user->update($data)` scrive anche `is_admin`, perché è in `$fillable` e fa parte dell'input. Nel database la colonna passa a 1 - `prima-attacco-db.png`: l'utente è diventato admin senza alcuna autorizzazione.

Perché è grave: l'attaccante ottiene accesso alla dashboard admin e può gestire utenti, ruoli e contenuti. Basta un parametro in più nella richiesta, nessuna vulnerabilità tecnica complessa.

## Mitigazione
Due correzioni complementari (ART18), entrambe necessarie per una difesa in profondità.

### 1. `$fillable` ridotto ai soli campi del profilo
In `app/Models/User.php` (righe 19-23) sono stati rimossi `is_admin`, `is_revisor` e `is_writer`. I campi dei ruoli non sono più assegnabili in blocco: anche se arrivassero al modello, Eloquent li scarterebbe.

```php
protected $fillable = [
    'name',
    'email',
    'password',
];
```

Le assegnazioni legittime dei ruoli (area admin) non passano dal mass assignment del profilo.

### 2. Il controller usa solo i dati validati
In `app/Http/Controllers/ProfileController.php`, metodo `update` (righe 20-45), il risultato di `validate()` viene salvato in `$data`, che contiene solo le chiavi presenti nelle regole (`name`, `email`, `password`, più `password_confirmation` che viene tolta). Prima si usava `$request->except('password_confirmation')`, cioè tutto l'input.

```php
$data = $request->validate([
    'name' => ['required', 'string', 'max:255'],
    'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
    'password' => ['nullable', 'string', 'min:8', 'confirmed'],
], [ /* messaggi di errore in italiano */ ]);

// CH6 mitigata (ART18): si usano solo i dati validati (name, email, password).
unset($data['password_confirmation']);
if (empty($data['password'])) {
    unset($data['password']);
}
$user->update($data);
```

Il principio è lo stesso dell'elenco chiuso già visto nella CH5: solo ciò che è esplicitamente previsto viene accettato. Se manca una delle due difese l'altra resta valida (il controller non passa campi extra; il modello non li scriverebbe comunque).

## Verifica
Test automatici:

- `tests/Feature/Art18MassAssignmentTest.php` (attacco con `is_admin`, `is_revisor`, `is_writer` nella richiesta: i ruoli restano invariati);
- `tests/Feature/Art17ProfileTest.php` (il profilo continua a funzionare per i campi legittimi).

```
php artisan test --filter="Art1[78]"
php artisan test
```

Verifica manuale ripetendo l'attacco con Burp: stessa `PATCH /profile` con `is_admin=1` aggiunto - `dopo-attacco-burp.png`. La richiesta viene accettata ma il parametro extra è ignorato: nel database `is_admin` resta 0 - `dopo-ruolo-db.png` - e il profilo dell'utente continua a mostrare un utente normale, senza accesso admin - `dopo-profilo-utente.png`.

### Limiti noti
- La protezione dipende da `$fillable` e dall'uso dei soli dati validati: chi in futuro aggiungesse un ruolo a `$fillable` o usasse `$request->all()` reintrodurrebbe il problema.
- Non esiste un controllo di audit sulle modifiche ai ruoli.

## Evidenze
Screenshot in `docs/img/ch6-mass-assignment/`. "Prima" indica lo stato vulnerabile (attacco riuscito: l'utente diventa admin); "dopo" indica lo stato mitigato (attacco fallito: `is_admin` resta 0).

Prima della mitigazione (attacco riuscito):

- Profilo dell'utente normale, prima dell'attacco.
  ![prima-profilo-utente](../img/ch6-mass-assignment/prima-profilo-utente.png)
- Database: ruolo dell'utente prima dell'attacco (`is_admin` = 0).
  ![prima-ruolo-db](../img/ch6-mass-assignment/prima-ruolo-db.png)
- Richiesta `PATCH /profile` intercettata con Burp, con il parametro extra `is_admin`.
  ![prima-attacco-burp](../img/ch6-mass-assignment/prima-attacco-burp.png)
- Database dopo l'attacco: l'utente è diventato admin.
  ![prima-attacco-db](../img/ch6-mass-assignment/prima-attacco-db.png)

Dopo la mitigazione (attacco fallito):

- Stessa richiesta Burp con il parametro extra, ripetuta dopo la mitigazione.
  ![dopo-attacco-burp](../img/ch6-mass-assignment/dopo-attacco-burp.png)
- Database: `is_admin` resta 0.
  ![dopo-ruolo-db](../img/ch6-mass-assignment/dopo-ruolo-db.png)
- Profilo dell'utente: nessun privilegio ottenuto.
  ![dopo-profilo-utente](../img/ch6-mass-assignment/dopo-profilo-utente.png)
