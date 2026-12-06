# Challenge 3 - Logging mancante per operazioni critiche

> Progetto didattico di cyber security, da eseguire solo in locale. Non inserire chiavi, token o dati sensibili nelle evidenze.

## Scenario
Il blog Laravel "The Aulab Post" gestisce utenti con ruoli (admin, revisor, writer) e operazioni critiche: login, cambio ruolo, creazione/modifica/eliminazione di articoli. Prima della mitigazione **nessun evento di sicurezza veniva registrato**:

- `Log` era importato in `AdminController` e `ArticleController` ma mai usato;
- i middleware `UserIsAdmin`, `UserIsRevisor`, `UserIsWriter` facevano solo un redirect con messaggio "Not Authorized", senza lasciare traccia;
- non esisteva alcun listener per login, logout, registrazione o login fallito;
- `config/logging.php` aveva solo il canale `single` (`laravel.log`), pensato per gli errori applicativi.

Rischio: **OWASP A09 - Security Logging and Monitoring Failures**. Senza log un brute force, un'escalation di privilegi o un abuso di ruolo passano inosservati e non si possono ricostruire a posteriori.

## Attacco
Eseguito in locale su `http://cyber.blog:8000`.

1. Tre login falliti sull'utente `writer@aulab.it` (brute force simulato) - vedi `prima-1.png`.
2. Ricerca di `writer@aulab.it` in `storage/logs/laravel.log`: **nessun risultato** - `prima-2.png`.
3. Login come writer e accesso a `/admin/dashboard`: redirect con "Not Authorized" - `prima-3.png`.
4. Ricerca di `admin/dashboard` in `laravel.log`: **nessun risultato** - `prima-4.png`.

Perché è grave: non c'è alcuna rilevazione (nessuno si accorge del tentativo), nessuna indagine è possibile (non si sa chi, quando, da dove) e gli eventi sono persi per sempre, perché non vengono mai scritti.

## Mitigazione
Un canale dedicato `security`, separato da `laravel.log`, con un tap che arricchisce e ripulisce ogni riga, e punti di log negli eventi critici.

**1. Canale `security`** (`config/logging.php`): file giornaliero `storage/logs/security.log`, 30 giorni, fuori dallo stack di default.

```php
'security' => [
    'driver' => 'daily',
    'path' => storage_path('logs/security.log'),
    'level' => env('LOG_SECURITY_LEVEL', 'info'),
    'days' => 30,
    'tap' => [App\Logging\SecurityLogTap::class],
    'replace_placeholders' => true,
],
```

**2. Tap** (`app/Logging/SecurityLogTap.php`): un processor sul Logger che gira *prima* della sostituzione dei segnaposto, aggiunge `ip` e `user_id`, oscura i valori di password, token, api key e dati finanziari con `[REDACTED]` e toglie CR/LF da messaggio e valori (contro la log injection).

```php
$logger->getLogger()->pushProcessor(fn (LogRecord $record) => $this->process($record));

private function process(LogRecord $record): LogRecord
{
    return $record->with(
        // CR/LF -> spazio: impedisce righe di log false (log injection)
        message: str_replace(["\r\n", "\r", "\n"], ' ', $record->message),
        context: $this->sanitize($record->context, 0),
        extra: $this->sanitize($record->extra, 0) + $this->requestInfo(),
    );
}

// chiavi considerate sensibili (frammenti, case-insensitive):
private const SENSITIVE_FRAGMENTS = [
    'pass', 'pwd', 'token', 'api_key', 'apikey', 'api-key', 'secret',
    'iban', 'card', 'carta', 'cvv', 'cvc', 'importo', 'amount',
    'saldo', 'balance', 'conto_corrente', 'numero_conto', 'account_number', 'authorization', 'cookie',
];

// dentro sanitize():
if ($this->isSensitiveKey($key)) {
    $out[$key] = self::MASK; // '[REDACTED]'
}
```

Esempio di oscuramento: `Log::channel('security')->info('test', ['api_key' => 'abc', 'iban' => 'IT00...', 'password' => 'x'])` produce `{"api_key":"[REDACTED]","iban":"[REDACTED]","password":"[REDACTED]"}`.

**3. Eventi di autenticazione** (`app/Listeners/SecurityEventSubscriber.php`, registrato in `AppServiceProvider` con `Event::subscribe(\App\Listeners\SecurityEventSubscriber::class);`). Per il login fallito si registra solo l'email, mai la password.

```php
public function onFailed(Failed $event): void
{
    $email = $event->credentials['email'] ?? null;

    Log::channel('security')->warning('auth.login_failed', [
        'email' => is_string($email) ? $email : null,
    ]);
}
```

**4. Eventi applicativi**

```php
// ArticleController
Log::channel('security')->info('article.created', ['actor_id' => Auth::id(), 'article_id' => $article->id]);

// AdminController::logRoleChange()
Log::channel('security')->info('role.changed', [
    'actor_id' => Auth::id(), 'target_id' => $target->id, 'role' => $role,
]);

// UserIsAdmin (analoghi UserIsRevisor e UserIsWriter)
Log::channel('security')->warning('access.denied', ['user_id' => Auth::id(), 'route' => $request->path(), 'area' => 'admin']);
```

**5. Fix collaterale** (`FortifyServiceProvider`): con `email[]=a` il rate limiter andava in errore 500; ora l'input non stringa diventa stringa vuota.

```php
$username = $request->input(Fortify::username());
$username = is_string($username) ? $username : '';
```

| Evento | Dove | Campi |
|---|---|---|
| `auth.login` | SecurityEventSubscriber | user_id |
| `auth.login_failed` | SecurityEventSubscriber | email |
| `auth.register` | SecurityEventSubscriber | user_id |
| `auth.logout` | SecurityEventSubscriber | user_id |
| `article.created` / `updated` / `deleted` | ArticleController | actor_id, article_id |
| `role.changed` | AdminController | actor_id, target_id, role |
| `access.denied` | UserIsAdmin / UserIsRevisor / UserIsWriter | user_id, route, area |

Ogni riga riceve in più `ip` e `user_id` (extra) dal tap.

### Accountability e non-repudiation
- **Accountability**: ogni azione critica è attribuibile a un utente preciso, con id, indirizzo IP e ora. Per i cambi ruolo si sa chi ha agito (`actor_id`) e su chi (`target_id`).
- **Non-repudiation** (non ripudio): un utente non può negare di avere compiuto un'azione che risulta registrata con il suo id, il suo IP e l'orario.
- **Limite**: il file è locale e modificabile da chi ha accesso al server, quindi il non ripudio è solo parziale. Inoltre l'attribuzione si basa su sessione e IP: con una sessione rubata, o con un proxy davanti all'app, l'azione verrebbe attribuita alla persona o all'indirizzo sbagliati. Servirebbero log centralizzati, append-only o firmati: è un limite noto, non implementato qui.

## Verifica
Test automatici: `tests/Feature/Art07SecurityLogChannelTest.php` (13 test) e `tests/Feature/Art08SecurityEventsTest.php` (20 test).

```
php artisan test --filter="Art07|Art08"
```

Verifica manuale, ripetendo l'attacco:

1. Tre login falliti: stessa pagina di prima (`dopo-1.png`).
2. In `storage/logs/security-2026-12-06.log` compaiono tre righe `auth.login_failed`, senza alcuna password (`dopo-2.png`).
3. Il writer su `/admin/dashboard` vede ancora "Not Authorized" (`dopo-3.png`).
4. Compare la riga `access.denied` con `user_id` 3, `route` `admin/dashboard`, `area` `admin` (`dopo-4.png`).

Confronto diretto: `prima-4.png` (nessun risultato) contro `dopo-4.png` (evento tracciato).

Estratto di log reale, senza dati sensibili. Gli orari sono in UTC (APP_TIMEZONE era UTC; ora italiana = +1 h, quindi 19:07-19:08); in seguito l'ambiente locale è stato portato a `APP_TIMEZONE=Europe/Rome`.

```
[2026-12-06 18:07:14] local.WARNING: auth.login_failed {"email":"writer@aulab.it"} {"ip":"127.0.0.1","user_id":null}
[2026-12-06 18:08:49] local.INFO: auth.login {"user_id":3} {"ip":"127.0.0.1","user_id":3}
[2026-12-06 18:08:52] local.WARNING: access.denied {"user_id":3,"route":"admin/dashboard","area":"admin"} {"ip":"127.0.0.1","user_id":3}
```

### Limiti noti
- L'oscuramento è per nome della chiave: valori sotto chiavi neutre non vengono filtrati.
- L'email del login fallito è in chiaro (dato personale, ma utile per rilevare un brute force).
- `auth.login` viene registrato anche con il login da remember-me.
- Alla registrazione compaiono sia `auth.register` sia `auth.login`.
- Contro la log injection vengono tolti solo CR/LF; i separatori Unicode U+2028/U+2029 restano (rischio basso: il context è scritto in JSON).
## Evidenze
Screenshot in `docs/img/ch3-logging/`.

Prima della mitigazione:

- Tre login falliti su `writer@aulab.it`.
  ![prima-1](../img/ch3-logging/prima-1.png)
- Ricerca dell'email in `laravel.log`: nessun risultato.
  ![prima-2](../img/ch3-logging/prima-2.png)
- Il writer su `/admin/dashboard`: redirect con "Not Authorized".
  ![prima-3](../img/ch3-logging/prima-3.png)
- Ricerca di `admin/dashboard` in `laravel.log`: nessun risultato.
  ![prima-4](../img/ch3-logging/prima-4.png)

Dopo la mitigazione:

- Tre login falliti, stessa pagina.
  ![dopo-1](../img/ch3-logging/dopo-1.png)
- Tre righe `auth.login_failed` in `security-2026-12-06.log`, senza password.
  ![dopo-2](../img/ch3-logging/dopo-2.png)
- Il writer su `/admin/dashboard`: ancora "Not Authorized".
  ![dopo-3](../img/ch3-logging/dopo-3.png)
- Riga `access.denied` con user_id 3, route `admin/dashboard`, area `admin`.
  ![dopo-4](../img/ch3-logging/dopo-4.png)
