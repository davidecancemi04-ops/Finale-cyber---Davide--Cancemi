# Challenge 1 - Rate limiter mancante

> Progetto didattico di cyber security, da eseguire solo in locale. Non inserire chiavi, token o dati sensibili nelle evidenze.

## Scenario
Il blog Laravel "The Aulab Post" espone una ricerca pubblica, `GET /articles/search`, raggiungibile da chiunque senza login. Prima della mitigazione né la ricerca né il resto del sito avevano **alcun limite di richieste**: un singolo client poteva inviarne migliaia al minuto.

Rischio: **Denial of Service (DoS)** per esaurimento delle risorse (CPU, database, PHP). Un flood ripetuto da un solo IP sovraccarica il server e rende il sito lento o irraggiungibile per gli utenti reali.

Le mitigazioni sono state due, in sequenza:

- **ART02**: rate limiter per IP (ricerca 30/min, sito 120/min). Il server risponde `429 Too Many Requests`.
- **ART03**: il solo limiter non basta. Il contatore si azzera ogni minuto, quindi un flood continuo riotteneva circa 30 risposte utili al minuto per sempre. Si aggiunge un blocco dell'IP per 10 minuti.

## Attacco
Eseguito in locale su `http://cyber.blog:8000`. Pagina bersaglio: la ricerca pubblica (`prima-pagina-ricerca.png`).

Comando PowerShell eseguito dall'utente: invia una richiesta ogni 0,5 secondi per 130 secondi e ogni 10 secondi stampa quante risposte 200 e quante 429 ha ricevuto.

```powershell
$url = "http://cyber.blog:8000/articles/search?query=test"; $fine = (Get-Date).AddSeconds(130); $ok = 0; $no = 0; $finestra = (Get-Date).AddSeconds(10); Write-Host "ORA       200   429"; while ((Get-Date) -lt $fine) { try { $r = Invoke-WebRequest -Uri $url -UseBasicParsing -TimeoutSec 5; $ok++ } catch { if ($_.Exception.Response -and [int]$_.Exception.Response.StatusCode -eq 429) { $no++ } else { Write-Host "errore: $($_.Exception.Message)" } }; if ((Get-Date) -ge $finestra) { Write-Host ("{0}  {1,4}  {2,4}" -f (Get-Date -Format "HH:mm:ss"), $ok, $no); $ok = 0; $no = 0; $finestra = (Get-Date).AddSeconds(10) }; Start-Sleep -Milliseconds 500 }
```

Risultati prima delle mitigazioni:

1. Senza alcun limite (prima di ART02) il flood riceve solo risposte 200: il server lavora a ogni richiesta (`prima-attacco-200.png`).
2. Con il solo limiter (dopo ART02) arrivano i 429 (`dopo-attacco-429.png`), ma circa 60 secondi dopo il primo colpo il limiter si azzera e tornano 13 risposte 200 alle 19:30:55 (`prima-flood-reset.png`). Un attaccante paziente ottiene così risposte utili per sempre e continua a pesare sul server.

## Mitigazione
Due livelli: limiter per IP (ART02) e blocco temporaneo dell'IP che insiste (ART03).

**1. Limiter nominati** (`app/Providers/AppServiceProvider.php`, ART02): la chiave è l'IP, quindi chi abusa non blocca gli altri. Superata la soglia Laravel risponde 429 con `Retry-After`.

```php
// Limiter stretto sulla ricerca pubblica (bersaglio tipico di un flood):
// 30 richieste al minuto per IP. La 31esima nello stesso minuto riceve 429.
RateLimiter::for('search', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));

// Limiter globale su tutte le rotte web: 30 e' troppo stretto per l'intero
// sito, quindi qui la soglia e' piu' alta (120/min per IP). Frena un attacco
// spalmato su molte rotte diverse senza penalizzare la navigazione normale.
RateLimiter::for('global', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));
```

**2. Rotta di ricerca** (`routes/web.php`):

```php
Route::get('/articles/search', [ArticleController::class, 'articleSearch'])->middleware('throttle:search')->name('articles.search');
```

**3. Registrazione dei middleware** (`bootstrap/app.php`): `throttle:global` su tutto il gruppo web; `BlockAbusiveIp` in *prepend*, così gira prima dei throttle, respinge subito gli IP bloccati e vede le 429 prodotte dai limiter.

```php
$middleware->web(append: ['throttle:global']);
// ART03 - Blocco IP di 10 minuti dopo 10 risposte 429 in un minuto.
$middleware->web(prepend: [\App\Http\Middleware\BlockAbusiveIp::class]);
```

**4. Blocco per IP** (`app/Http/Middleware/BlockAbusiveIp.php`, ART03): un IP che prende 10 risposte 429 in 60 secondi viene bloccato per 600 secondi su **tutte** le rotte web. `Retry-After` indica i secondi residui. La scadenza è salvata una sola volta, quindi le richieste durante il blocco **non lo allungano**. L'evento `ip.blocked` va nel canale `security` (CH3) e contiene solo l'IP.

```php
private const MAX_429 = 10;         // risposte 429 che fanno scattare il blocco
private const WINDOW_SECONDS = 60;  // finestra di conteggio
private const BLOCK_SECONDS = 600;  // durata del blocco (10 minuti)

public function handle(Request $request, Closure $next): Response
{
    $ip = (string) $request->ip();
    $blockKey = "ip-block:{$ip}";

    // (a) IP gia' bloccato: 429 immediato con i secondi residui.
    $until = Cache::get($blockKey);
    if (is_int($until) && $until > now()->getTimestamp()) {
        // max(1, ...) evita un Retry-After a 0 o negativo.
        $retry = max(1, $until - now()->getTimestamp());

        return response('Too Many Requests', 429, ['Retry-After' => (string) $retry]);
    }

    $response = $next($request);

    // (b) Contiamo solo le 429 prodotte dai limiter (dopo $next).
    if ($response->getStatusCode() === 429) {
        $countKey = "ip-429:{$ip}";
        // add() crea il contatore con TTL fisso di 60s solo se non esiste:
        // la finestra parte dalla prima 429 e non si rinnova a ogni colpo.
        Cache::add($countKey, 0, self::WINDOW_SECONDS);
        $count = Cache::increment($countKey);

        if ($count >= self::MAX_429) {
            Cache::put($blockKey, now()->getTimestamp() + self::BLOCK_SECONDS, self::BLOCK_SECONDS);
            Cache::forget($countKey);
            Log::channel('security')->warning('ip.blocked', ['ip' => $ip, 'seconds' => self::BLOCK_SECONDS]);
        }
    }

    return $response;
}
```

| Livello | Soglia | Effetto |
|---|---|---|
| `throttle:search` | 30 richieste/min per IP su `/articles/search` | 429 + `Retry-After` |
| `throttle:global` | 120 richieste/min per IP su tutto il web | 429 + `Retry-After` |
| `BlockAbusiveIp` | 10 risposte 429 in 60 s | blocco di 600 s su tutte le rotte |

## Verifica
Test automatici: `tests/Feature/Art02RateLimiterTest.php` (limiter e 429) e `tests/Feature/Art03IpBlockTest.php` (8 test con tempo simulato).

```
php artisan test --filter="Art02|Art03"
```

Verifica manuale, ripetendo l'attacco dopo ART03:

1. Prime 30 risposte 200, poi 429; dalla decima 429 scatta il blocco e restano solo 429 (`dopo-flood-blocco.png`).
2. Secondo flood durante il blocco: per 130 secondi 0 risposte 200, anche se il limiter della ricerca si era già azzerato (`dopo-flood-ancora-bloccato.png`).
3. Il blocco vale su tutte le rotte: la home `/` mostra "Too Many Requests" (`dopo-home-429.png`). Alle 13:16:15 rispondeva 429 con `Retry-After: 89`: scadenza 13:17:44, cioè 10 minuti esatti dal blocco delle 13:07:44, non allungata dal secondo flood.
4. Passati 10 minuti la home torna normale (`dopo-sblocco.png`).
5. Nel log `security` compare una sola riga `ip.blocked` con `{"ip":"127.0.0.1","seconds":600}`.

Confronto diretto: `prima-flood-reset.png` (dopo i 429 tornano le risposte 200) contro `dopo-flood-ancora-bloccato.png` (nessuna risposta 200).

### Limiti noti
- `$request->ip()` senza `trustProxies`: l'header `X-Forwarded-For` è ignorato, quindi non si può falsificare l'IP. Se si aggiunge un proxy, va configurato fidandosi solo del suo IP.
- Più utenti dietro lo stesso NAT condividono lo stesso IP e quindi anche il blocco.
- Con più server serve una cache condivisa (es. Redis), altrimenti ogni server conta per conto suo.
- Il contatore è a finestra fissa: a cavallo tra due finestre si può ottenere un breve picco.

## Evidenze
Screenshot in `docs/img/ch1-rate-limiter/`.

Prima della mitigazione:

- Pagina di ricerca pubblica, bersaglio del flood.
  ![prima-pagina-ricerca](../img/ch1-rate-limiter/prima-pagina-ricerca.png)
- Flood senza limiti (prima di ART02): tutte risposte 200.
  ![prima-attacco-200](../img/ch1-rate-limiter/prima-attacco-200.png)
- Solo ART02: dopo i 429, circa 60 secondi dopo il primo colpo tornano 13 risposte 200 (19:30:55): il limiter si azzera.
  ![prima-flood-reset](../img/ch1-rate-limiter/prima-flood-reset.png)

Dopo la mitigazione:

- ART02: arrivano i 429.
  ![dopo-attacco-429](../img/ch1-rate-limiter/dopo-attacco-429.png)
- ART03: 30 risposte 200, poi 429 e dalla decima solo 429.
  ![dopo-flood-blocco](../img/ch1-rate-limiter/dopo-flood-blocco.png)
- Secondo flood durante il blocco: in 130 secondi 0 risposte 200, anche se il limiter della ricerca si era già azzerato.
  ![dopo-flood-ancora-bloccato](../img/ch1-rate-limiter/dopo-flood-ancora-bloccato.png)
- La home `/` mostra "Too Many Requests": il blocco vale su tutte le rotte.
  ![dopo-home-429](../img/ch1-rate-limiter/dopo-home-429.png)
- Passati 10 minuti la home torna normale.
  ![dopo-sblocco](../img/ch1-rate-limiter/dopo-sblocco.png)
