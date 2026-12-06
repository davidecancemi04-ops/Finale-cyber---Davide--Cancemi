# Setup e gate di progetto (ART00)

Progetto didattico di cyber security, solo in locale. Il programma resta com'è: si interviene solo sulla sicurezza.

## Esito iniziale dei controlli

### `php artisan test`
- 10 test: 7 passati, 3 falliti (prima della creazione di questo file).
- `ExampleTest` (preesistente) fallisce: la home risponde 500 perché manca la build di Vite (`public/build/manifest.json`). Va eseguita dall'utente: `npm install` e `npm run build`. Il codice non è stato toccato.
- I due test di `Art00SetupTest` sul README fallivano solo perché questo file non esisteva.

### `php vendor/bin/pint --test`
- 60 file controllati, 26 con problemi di stile (es. `routes/web.php`). Non corretti: solo annotato.
- Decisione dell'utente: i file non vengono riformattati, così il programma resta identico, e il lint è stato tolto dal gate (META del contratto).

### `composer audit`
- 66 advisory su 17 pacchetti. Non corretti: solo annotato (SEC09 sarà trattato in seguito).
- critical: laravel/framework (1), livewire/livewire (1)
- high: league/commonmark (9), laravel/framework (2), symfony/http-foundation (2), guzzlehttp/guzzle (1), phpunit/phpunit (1), symfony/mime (1), symfony/process (1), symfony/yaml (1)
- medium: guzzlehttp/guzzle (8), league/commonmark (6), guzzlehttp/psr7 (4), laravel/framework (2), symfony/routing (2), livewire/livewire, nesbot/carbon, psy/psysh, symfony/http-foundation, symfony/mailer, symfony/mime (1 ciascuno)
- low: symfony/yaml (3), laravel/framework (2), league/flysystem, symfony/http-foundation, symfony/polyfill-intl-idn (1 ciascuno)
- gravità non indicata: laravel/framework (1), symfony/http-foundation (3), symfony/http-kernel (2), symfony/routing (3), symfony/yaml (1)

### Dopo l'aggiornamento delle dipendenze (SEC09)
- `composer update` restando su Laravel 11 (vincoli di `composer.json` invariati): laravel/framework 11.4.0 → 11.57.2, livewire/livewire 3.5.2 → 3.8.12, e patch delle altre librerie. Il blocco di sicurezza di Composer è stato disattivato solo per questo comando, perché rifiuta tutte le versioni 11.x.
- Restano 5 advisory, tutte su laravel/framework, senza nessuna versione 11.x che le corregga:
  - high: CRLF injection nella regola di validazione `email` di default (PKSA-3r5d-mb8f-1qw9 e il duplicato PKSA-mdq4-51ck-6kdq / CVE-2026-48019);
  - high (aggiunta il 2026-12-03): Denial of service con corpo JSON costruito ad arte (PKSA-273f-gxck-7gpy / CVE-2026-142612), corretta solo da Laravel 12.74;
  - high (aggiunta il 2026-12-06): Denial of service nella validazione numerica con esponente estremo (PKSA-7567-ypy7-f3yn / CVE-2026-142610), corretta solo da Laravel 12.74;
  - medium: Temporary Signed URL Path Confusion;
  - low: Task Output Injection nel Concurrency Process; XSS nella pagina di debug (CVE-2026-102279).
- Rischio accettato: è un progetto didattico solo in locale e passare a Laravel 12 cambierebbe il programma. In `composer.json` (`config.audit`) le high CRLF e DoS JSON sono ignorate con il motivo (la seconda accettata dall'utente il 2026-12-03) e low/medium non bloccano. Così `composer audit` non segnala high o critical aperte non motivate (SEC09).
- Mitigazione possibile in futuro: passare a Laravel 12, oppure usare la regola `email:rfc,strict` e rifiutare i caratteri di controllo dove l'email finisce in intestazioni di posta.

## Prerequisiti a carico dell'utente

| Prerequisito | Cosa fare se manca |
|---|---|
| Voci nel file hosts di Windows: `cyber.blog`, `internal.admin`, `internal.finance` (127.0.0.1) | Aggiungerle come amministratore in `C:\Windows\System32\drivers\etc\hosts`. Senza, i siti non si raggiungono: fermarsi. |
| Database MySQL attivo, con i dati di accesso in `.env` | Avviare MySQL, creare il database e compilare `DB_*` in `.env`, poi `php artisan migrate`. Senza, l'app dà errore: fermarsi. |
| Chiave NewsAPI in `.env` (`NEWSAPI_API_KEY`) | Registrarsi su NewsAPI e inserire la chiave solo in `.env` (ignorato da git), mai in `.env.example`. Senza, le notizie non si caricano: fermarsi. |

Questi controlli (remote git, hosts, database, chiave NewsAPI) stanno in `tests/Feature/Art00SetupTest.php`: se manca qualcosa, il messaggio d'errore compare nell'output di `php artisan test`.

URL: `cyber.blog:8000`, `internal.admin:8000`, `internal.finance:8001`. `.env` è in `.gitignore`; `.env.example` contiene `APP_URL=http://cyber.blog:8000` e nessuna chiave reale.

## Struttura documentazione
`docs/challenges`, `docs/bonus`, `docs/img`.
