# Documentazione bonus

Raccolta dei cinque bonus del progetto: per ciascuno sono descritti lo scenario, la mitigazione (con il codice reale), la verifica con test automatici e le evidenze (screenshot). Nel documento non compaiono password, chiavi o token.

## Indice

1. [Bonus 1 - Rate limiter sul login Fortify](#bonus-1---rate-limiter-sul-login-fortify)
2. [Bonus 2 - Header anti-clickjacking](#bonus-2---header-anti-clickjacking)
3. [Bonus 3 - Analisi ricerca full text con Scout](#bonus-3---analisi-ricerca-full-text-con-scout)
4. [Bonus 4 - Triage della scansione OWASP ZAP](#bonus-4---triage-della-scansione-owasp-zap)
5. [Bonus 5 - Policies Laravel per gli articoli](#bonus-5---policies-laravel-per-gli-articoli)

## Bonus 1 - Rate limiter sul login Fortify

### Scenario
Il login (Fortify) accetta tentativi illimitati: un attaccante potrebbe tentare molte password per la stessa email (brute force). Il limiter `login` era già presente nel progetto: per decisione presa non è stato scritto codice nuovo, il bonus consiste nel verificarlo con test.

### Attacco
Sequenza di tentativi di login sbagliati con la stessa email dallo stesso IP: dal sesto tentativo nel minuto la risposta è 429 con `Retry-After`.

### Mitigazione
Limite di 5 tentativi al minuto per chiave `email|IP` (`app/Providers/FortifyServiceProvider.php`, righe 36-43):

```php
RateLimiter::for('login', function (Request $request) {
    // L'input puo' non essere una stringa (es. email[]=a): in quel caso si usa stringa vuota, niente 500
    $username = $request->input(Fortify::username());
    $username = is_string($username) ? $username : '';
    $throttleKey = Str::transliterate(Str::lower($username).'|'.$request->ip());

    return Limit::perMinute(5)->by($throttleKey);
});
```

Non esiste un limite per solo IP su questa rotta: a frenare più email dallo stesso IP sono `throttle:global` (120 richieste/min, CH1) e il blocco IP di ART03.

### Verifica
Test: `tests/Feature/Art20LoginRateLimiterTest.php` (7 test, con tempo simulato): limiter da 5/minuto collegato a Fortify e alla rotta; sesto tentativo con 429 e `Retry-After`; login corretto dopo la scadenza dei 60 secondi; contatori separati per IP ed email; maiuscole/minuscole dell'email non aggirano il limite; input di tipo errato o vuoto senza errori e corpo 429 pulito; blocco ancora attivo a metà finestra.

Comando: `php artisan test --filter=Art20`

### Evidenze
Nessuno screenshot: verificato con test automatici.

## Bonus 2 - Header anti-clickjacking

### Scenario
Senza header di protezione una pagina esterna può incorniciare il sito in un iframe e ingannare l'utente facendogli cliccare elementi nascosti (clickjacking).

### Attacco
Pagina esterna con un `<iframe>` che carica il sito: prima della mitigazione il sito viene mostrato nell'iframe.

### Mitigazione
Middleware globale `app/Http/Middleware/FrameGuard.php` (righe 19-28 (commenti omessi)), che imposta i due header su ogni risposta (anche 404, 419, 429):

```php
$response = $next($request);

$response->headers->set('X-Frame-Options', 'DENY');
$response->headers->set('Content-Security-Policy', "frame-ancestors 'self'");

return $response;
```

Registrazione in `bootstrap/app.php` riga 25: `$middleware->append(FrameGuard::class);`. La CSP contiene volutamente solo `frame-ancestors`: una CSP completa romperebbe TinyMCE, Vite e Livewire (vedi Bonus 4).

### Verifica
Test: `tests/Feature/Art21SecurityHeadersTest.php`: header presenti su home e login, su 404, sulle risposte POST e sulle risposte 429 e superiori; la CSP contiene solo `frame-ancestors`; la pagina con l'editor continua a funzionare.

Comando: `php artisan test --filter=Art21`

### Evidenze
![Prima: il sito viene caricato nell'iframe della pagina esterna](../img/bonus2-clickjacking/prima-iframe.png)

*Prima: il sito è caricato nell'iframe.*

![Dopo: l'iframe è bloccato dal browser](../img/bonus2-clickjacking/dopo-iframe.png)

*Dopo: l'iframe è bloccato.*

## Bonus 3 - Analisi ricerca full text con Scout

### Scenario
La ricerca `GET /articles/search` usa Laravel Scout con driver TNTSearch. Si analizza il rischio di SQL injection tramite il campo `query` (SEC12).

### Attacco
Ricerca con il payload `' OR 1=1 --` (e altri input anomali): pagina 200, nessun risultato, nessun errore SQL. Il tentativo di SQL injection è fallito.

### Mitigazione
Nessuna correzione necessaria: la ricerca passa da Scout/TNTSearch e il filtro usa query con binding. Codice in `app/Http/Controllers/ArticleController.php`, righe 201-205:

```php
public function articleSearch(Request $request){
    $query = $request->input('query');
    $articles = Article::search($query)->where('is_accepted', true)->orderBy('created_at', 'desc')->get();
    return view('articles.search-index', compact('articles', 'query'));
}
```

### Verifica
Test: `tests/Feature/Art23ScoutSearchTest.php` (ricerca con input ostili senza errori) e `tests/Feature/Art23DocsTest.php` (struttura del documento ed evidenze).

Comando: `php artisan test --filter=Art23`

Dettagli: [bonus3-scout-fulltext.md](bonus3-scout-fulltext.md)

### Evidenze
![Input del payload di SQL injection nella ricerca](../img/bonus3-scout/prima-sqli-input.png)

*Payload inserito nella ricerca.*

![Risultato della ricerca: nessun errore, nessun articolo](../img/bonus3-scout/prima-sqli-risultato.png)

*Risultato: nessun errore SQL e nessun risultato.*

## Bonus 4 - Triage della scansione OWASP ZAP

### Scenario
Scansione del sito locale con OWASP ZAP 2.17.1 e classificazione di ogni avviso: corretto, accettato o rimandato, sempre con un motivo.

### Attacco
Scansione passiva con spider (rate limit di ZAP a 1 richiesta al secondo, per non far scattare il limite globale e il blocco IP) e scansione attiva: 685 richieste, 0 nuovi avvisi. In totale 14 avvisi passivi: 1 High accettato con motivo, 5 Medium e 5 Low tra rimandati e accettati, 3 informativi.

### Mitigazione
Nessun codice modificato: gli avvisi sono documentati con decisione e motivo. Gli avvisi CSP e SRI sono rimandati perché richiedono di togliere script e stili inline e di ospitare TinyMCE in locale; la CSP del Bonus 2 è volutamente minima (`app/Http/Middleware/FrameGuard.php`, riga 26: `frame-ancestors 'self'`).

### Verifica
Test: `tests/Feature/Art24DocsTest.php` (struttura del documento di triage ed evidenze).

Comando: `php artisan test --filter=Art24`

Dettagli: [bonus4-owasp-zap.md](bonus4-owasp-zap.md)

### Evidenze
![ZAP avviato sul sito](../img/bonus4-zap/prima-zap-avviato.png)

*ZAP avviato.*

![Risultato dello spider](../img/bonus4-zap/prima-spider.png)

*Spider: pagine trovate.*

![Elenco degli avvisi della scansione](../img/bonus4-zap/prima-scansione-avvisi.png)

*Avvisi della scansione.*

Report completo di ZAP: [zap-report.html](../img/bonus4-zap/zap-report.html).

## Bonus 5 - Policies Laravel per gli articoli

### Scenario
Un utente con ruolo writer poteva modificare o cancellare gli articoli di altri utenti: il controllo era solo sul ruolo, non sulla proprietà dell'articolo (SEC11).

### Attacco
Prima della mitigazione un writer (utente 10) ha cancellato l'articolo di un altro utente con `DELETE /articles/destroy/<slug>` dalla console del browser. Dopo la mitigazione la stessa richiesta riceve 403.

### Mitigazione
`app/Policies/ArticlePolicy.php` (righe 11-26): il superadmin può tutto, update e delete solo per l'autore writer:

```php
public function before(User $user): ?bool
{
    return $user->isSuperAdmin() ? true : null;
}

public function update(User $user, Article $article): bool
{
    return (bool) $user->is_writer && $user->id === $article->user_id;
}

public function delete(User $user, Article $article): bool
{
    return $this->update($user, $article);
}
```

`User::isSuperAdmin()` (`app/Models/User.php`, righe 49-52) è vero se l'utente è admin, writer e revisor. Nel controller `app/Http/Controllers/ArticleController.php` si chiama `$this->authorize('update', $article)` (righe 114 e 124) e `$this->authorize('delete', $article)` (riga 178); `RevisorController` usa `review` per approvare, rifiutare e ripristinare.

Limite: un admin semplice o un writer non revisor viene fermato prima dai middleware con un 302.

### Verifica
Test: `tests/Feature/Art25ArticlePolicyTest.php` (20 test): autore e superadmin autorizzati, altri utenti con 403 su modifica, aggiornamento ed eliminazione, regole di `review` per il revisor, `isSuperAdmin()` con ruoli mancanti.

Comando: `php artisan test --filter=Art25`

### Evidenze
![Prima: cancellazione dell'articolo altrui dalla console](../img/bonus5-policies/prima-console-delete.png)

*Prima: la DELETE dalla console ha successo.*

![Dopo: la stessa richiesta riceve 403](../img/bonus5-policies/dopo-console-delete.png)

*Dopo: risposta 403.*
