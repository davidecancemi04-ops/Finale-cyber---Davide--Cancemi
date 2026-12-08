# Challenge 4 - SSRF e CORS

> Progetto didattico di cyber security, da eseguire solo in locale. Non inserire chiavi, token o dati sensibili nelle evidenze.

## Scenario
Il blog Laravel "The Aulab Post" mostra le ultime notizie con il componente Livewire `LatestNews` (`app/Livewire/LatestNews.php`) e ha un servizio interno finanziario raggiungibile solo dal server (`http://internal.finance:8001/user-data.php`, protetto da controllo su Referer/IP). Prima della mitigazione:

- `LatestNews` usava la proprietà pubblica `selectedApi` **direttamente come URL** da chiamare lato server; la select in `resources/views/livewire/latest-news.blade.php` conteneva URL completi. Le proprietà pubbliche Livewire arrivano dal client, quindi sono manomettibili;
- `app/Services/HttpService.php` aveva una allowlist di host scritta nel codice (`internal.finance`, `newsapi.org`) e **nessun controllo di ruolo**: anche un writer o un utente anonimo potevano ottenere i dati finanziari. Il servizio aggiungeva sempre il Referer `cyber.blog:8000`, richiesto dal servizio interno;
- `config/cors.php` aveva `allowed_origins => ['*']` con `supports_credentials => true`: qualsiasi origine esterna riceveva `Access-Control-Allow-Origin` riflesso e le credenziali.

Rischio: **OWASP A10 - Server-Side Request Forgery (SSRF)** e **A05 - Security Misconfiguration** (CORS permissivo). Con la SSRF il server diventa un proxy che l'attaccante usa per raggiungere risorse interne a cui lui non arriva direttamente.

## Attacco
Eseguito in locale su `http://cyber.blog:8000`.

1. Accesso diretto dal browser al servizio finanziario: **negato**, perché controlla Referer/IP - `prima-accesso-diretto-negato.png`.
2. **SSRF via LatestNews**: in Burp, nella `POST /livewire/update`, si imposta `updates.selectedApi = http://internal.finance:8001/user-data.php`. Il server chiama l'URL con il Referer giusto e restituisce i dati finanziari (saldi, carte) - `prima-attacco-riuscito.png`.
3. **HttpService senza controllo ruolo**: in `php artisan tinker`, loggato come writer (`is_admin=0`), `getRequest('http://internal.finance:8001/user-data.php')` restituisce comunque il JSON finanziario - `prima-httpservice-writer.png`.
4. **CORS permissivo**: `curl -H "Origin: http://evil.example" http://cyber.blog:8000/` risponde con `Access-Control-Allow-Origin: http://evil.example` e `Access-Control-Allow-Credentials: true` - `prima-cors-origine-riflessa.png`.

Perché è grave: l'attaccante aggira la protezione del servizio interno (che si fida del server), qualunque utente ottiene dati riservati e, col CORS aperto, una pagina su un sito malevolo potrebbe leggere risposte autenticate dal browser della vittima.

## Mitigazione
Tre livelli di difesa, uno per ogni punto debole. Il principio comune è l'allowlist: si accetta solo ciò che è elencato esplicitamente, tutto il resto è rifiutato.

### 1. Whitelist di fonti in LatestNews (ART10)
La select invia solo **chiavi** (`it`, `gb`, `us`), mai URL. `fetchNews()` accetta solo una chiave presente in `config('news.sources')`: altrimenti errore di validazione su `selectedApi` e **nessuna richiesta in uscita**. L'URL è costruito solo lato server; la chiave NewsAPI è letta da `env('NEWSAPI_API_KEY')` e non compare mai nel client.

`config/news.php`:

```php
'sources' => [
    'it' => 'https://newsapi.org/v2/top-headlines?country=it',
    'gb' => 'https://newsapi.org/v2/top-headlines?country=gb',
    'us' => 'https://newsapi.org/v2/top-headlines?country=us',
],
'api_key' => env('NEWSAPI_API_KEY'),
```

`app/Livewire/LatestNews.php`:

```php
$sources = config('news.sources', []);
$key = $this->selectedApi;

// Whitelist stretta: solo stringhe che coincidono esattamente con una chiave configurata.
if (!is_string($key) || !array_key_exists($key, $sources)) {
    $this->news = null;
    $this->addError('selectedApi', 'Selezione non valida: scegli un paese dall\'elenco.');
    return;
}

// L'URL è costruito solo lato server a partire dalla config.
$url = $sources[$key];
```

Ruolo della whitelist: l'input dell'utente non è più un URL ma un indice in un elenco chiuso. Anche se la richiesta Livewire viene manomessa, il valore `http://internal.finance:8001/...` non è una chiave valida e non genera alcuna chiamata.

### 2. Ruoli e allowlist su HttpService (ART11)
Difesa in profondità: anche se un altro punto del codice passasse un URL sbagliato, `HttpService` blocca. La allowlist degli host ora sta in `config/http.php` e associa a ogni host il ruolo richiesto:

```php
// host => ruolo richiesto (null = nessun ruolo richiesto)
'allowed_hosts' => [
    'newsapi.org' => null,
    'internal.finance' => 'admin',
],
```

Verso gli host che richiedono un ruolo, il controllo avviene **prima di ogni richiesta** in `app/Services/HttpService.php`:

```php
$requiredRole = $allowedHosts[$host];
if ($requiredRole !== null && !auth()->user()?->is_admin) {
    abort(403);
}
```

Inoltre le richieste hanno un timeout e `allow_redirects=false` (un redirect non può portare verso un host fuori allowlist); il Referer richiesto dal servizio interno continua a essere inviato. Il ruolo `admin` copre sia admin sia superadmin, perché entrambi hanno `is_admin=true`: la dashboard admin continua a funzionare. Writer, revisor e anonimi ricevono 403.

### 3. CORS con origini ristrette (ART12)
`config/cors.php`: `allowed_origins` passa da `['*']` a un elenco chiuso, mai asterisco.

```php
'allowed_origins' => ['http://cyber.blog:8000', 'http://internal.admin:8000'],
```

Perché `'*'` con le credenziali è pericoloso: il browser deve decidere se una pagina di un altro sito può leggere la risposta. Con `*` (riflesso come origine) e `Access-Control-Allow-Credentials: true`, qualsiasi sito esterno può fare richieste con i cookie della vittima e leggerne le risposte, annullando di fatto la same-origin policy. Con l'allowlist chiusa solo le due origini fidate ricevono `Access-Control-Allow-Origin`; per tutte le altre l'header non viene emesso e il browser blocca la lettura.

## Verifica
Test automatici (tutti verdi):

- `tests/Feature/Art10LatestNewsWhitelistTest.php`
- `tests/Feature/Art11HttpServiceRoleTest.php`
- `tests/Feature/Art12CorsAllowlistTest.php`

```
php artisan test --filter="Art10|Art11|Art12"
```

Verifica manuale, ripetendo l'attacco:

1. SSRF via LatestNews con `selectedApi` manomessa: ora risponde "Selezione non valida", nessun dato finanziario - `dopo-attacco-bloccato.png`.
2. `HttpService` da writer in tinker: `HttpException` 403 al posto dei dati - `dopo-httpservice-writer-403.png`.
3. `curl` con `Origin: http://evil.example`: nessun `Access-Control-Allow-Origin` nella risposta - `dopo-cors-origine-bloccata.png`.

### Limiti noti
- La allowlist di host in `config/http.php` va mantenuta a mano: un host aggiunto per errore amplia la superficie.
- Il controllo di ruolo si basa su `is_admin`: non distingue admin da superadmin (scelta voluta).
- CORS protegge solo i browser: un client non-browser (curl) può comunque inviare qualsiasi `Origin`; non sostituisce autenticazione e autorizzazione.

## Evidenze
Screenshot in `docs/img/ch4-ssrf-cors/`.

Prima della mitigazione:

- Accesso diretto al servizio finanziario dal browser: negato.
  ![prima-accesso-diretto-negato](../img/ch4-ssrf-cors/prima-accesso-diretto-negato.png)
- SSRF via LatestNews riuscita: il server restituisce i dati finanziari.
  ![prima-attacco-riuscito](../img/ch4-ssrf-cors/prima-attacco-riuscito.png)
- HttpService da writer: ottiene comunque il JSON finanziario.
  ![prima-httpservice-writer](../img/ch4-ssrf-cors/prima-httpservice-writer.png)
- CORS: l'origine esterna viene riflessa insieme alle credenziali.
  ![prima-cors-origine-riflessa](../img/ch4-ssrf-cors/prima-cors-origine-riflessa.png)

Dopo la mitigazione:

- SSRF via LatestNews bloccata: "Selezione non valida".
  ![dopo-attacco-bloccato](../img/ch4-ssrf-cors/dopo-attacco-bloccato.png)
- HttpService da writer: HttpException 403.
  ![dopo-httpservice-writer-403](../img/ch4-ssrf-cors/dopo-httpservice-writer-403.png)
- CORS: l'origine esterna non riceve più `Access-Control-Allow-Origin`.
  ![dopo-cors-origine-bloccata](../img/ch4-ssrf-cors/dopo-cors-origine-bloccata.png)
