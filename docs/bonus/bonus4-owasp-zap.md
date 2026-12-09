# Bonus 4 - Triage della scansione OWASP ZAP

## Scenario

Scansione automatica del sito locale `http://cyber.blog:8000` con OWASP ZAP 2.17.1 (Checkmarx), eseguita il 2026-12-09. L'obiettivo è classificare ogni avviso: corretto, accettato (con motivo) o rimandato (con motivo). Nessun dato sensibile è riportato nel documento: nel testo la chiave pubblica di TinyMCE è indicata come `<chiave pubblica>` (è comunque una chiave client già presente nel layout committato; lo screenshot dello spider ne mostra una parte troncata).

## Attacco

Come è stata eseguita la scansione:

- ZAP 2.17.1 con JRE Temurin 21; Burp chiuso perché occupava la porta 8080 del proxy.
- Regola Rate Limit (Opzioni, Network, Rate Limit) su `cyber.blog` a 1 richiesta al secondo: il sito blocca oltre 120 richieste al minuto per IP e banna l'IP per 10 minuti (CH1, `AppServiceProvider.php:46`, `BlockAbusiveIp.php:25`).
- Scansione automatica, spider tradizionale attivo, spider AJAX no, **non autenticata**.
- Lo spider ha trovato tra l'altro `/`, `/careers`, `/register`, `/login`, `/articles/create`, `/articles/category/1`, `/articles/user/10`, `/articles/show/...`, `/articles/search?query=ZAP`. Fuori scope `cdn.tiny.cloud` e `internal.admin:8000`.
- Scansione attiva: 685 richieste; nelle richieste controllate solo risposte 200/404 e nessun 429 (il rate limit di ZAP a 1 req/s resta sotto il limite globale di 120/min; il limiter `search` a 30/min poteva scattare solo su richieste di fila a /articles/search). Nuovi avvisi dalla scansione attiva: 0 (nessuna SQLi, XSS, path traversal o simili trovata).
- Totale 14 avvisi, tutti dalla scansione passiva.

## Triage dei finding

| Finding | Gravità | Decisione | Motivo |
|---|---|---|---|
| PHP Version with Known Vulnerabilities | High | accettato | Evidenza `X-Powered-By: PHP/8.3.36` su `/` (CWE-1395). Ambiente solo locale: PHP è quello installato sul PC e non fa parte del codice della repo; ZAP deduce la versione dall'header. Per un deploy: ultima patch supportata e `expose_php = Off`. Rischio residuo trascurabile in locale. |
| CSP: Failure to Define Directive with No Fallback | Medium | rimandato | La CSP del Bonus 2 (`app/Http/Middleware/FrameGuard.php:26`) contiene di proposito solo `frame-ancestors 'self'` contro il clickjacking (CWE-693). Una CSP completa richiede di togliere script e stili inline (TinyMCE, Livewire, Bootstrap): lavoro a parte. |
| CSP: Wildcard Directive | Medium | rimandato | Senza `default-src` tutto è permesso; stesso motivo della riga precedente. |
| CSP: script-src unsafe-inline | Medium | rimandato | Stesso motivo: serve rimuovere gli script inline prima di una CSP completa. |
| CSP: style-src unsafe-inline | Medium | rimandato | Stesso motivo: serve rimuovere gli stili inline prima di una CSP completa. |
| Sub Resource Integrity Attribute Missing | Medium | rimandato | `<script src="https://cdn.tiny.cloud/1/<chiave pubblica>/tinymce/7/tinymce.min.js">` in `resources/views/components/layout.blade.php:27` (CWE-345). Il CDN serve una versione mobile (`/7/`): un hash SRI fisso si romperebbe a ogni aggiornamento. Soluzione futura: TinyMCE self-hosted a versione fissa. |
| Big Redirect Detected (Potential Sensitive Information Leak) | Low | accettato | 4 istanze (`/articles/create`, `/careers`, `/login`, `/register`; CWE-201). Sono i redirect standard di Laravel (guest verso login, dopo POST): il corpo è solo la pagina "Redirecting to" con l'URL, senza dati sensibili. |
| Cookie No HttpOnly Flag | Low | accettato | Cookie `XSRF-TOKEN` (CWE-1004). Per design Laravel lo lascia leggibile da JavaScript (axios lo rimanda come header `X-XSRF-TOKEN`). Il cookie di sessione `cyberblog_session` è HttpOnly e non è segnalato. |
| Cross-Domain JavaScript Source File Inclusion | Low | rimandato | Script TinyMCE da `cdn.tiny.cloud` (CWE-829). Fonte fidata, URL fisso nel layout non controllabile dall'utente; si risolve insieme alla riga SRI con TinyMCE self-hosted. |
| Server Leaks Information via "X-Powered-By" HTTP Response Header | Low | rimandato | `X-Powered-By: PHP/8.3.36` (CWE-497). Si risolve con `expose_php = Off` (configurazione PHP dell'ambiente, fuori dalla repo) o rimuovendo l'header in un middleware. Legato al finding PHP. |
| X-Content-Type-Options Header Missing | Low | rimandato | Su `/`, `/login`, `/register`, `robots.txt` (CWE-693). Correzione semplice (`nosniff` nel middleware degli header di sicurezza, accanto a FrameGuard), non fatta qui perché ART24 è solo documentazione. I file statici serviti direttamente (`robots.txt`) con `php artisan serve` non passano dal middleware. |
| Authentication Request Identified | Informativo | accettato | `/login`, parametri email e password. Solo informativo, nessuna azione. |
| Modern Web Application | Informativo | accettato | Informativo: il sito usa JavaScript lato client. |
| Session Management Response Identified | Informativo | accettato | 17 istanze, cookie `cyberblog_session` e `XSRF-TOKEN`. Solo informativo. |

Nessun finding High resta senza motivo scritto.

## Mitigazione

Cosa resta da fare, in ordine di valore:

1. `php.ini` dell'ambiente di deploy (risolve i due finding su PHP/X-Powered-By):

```ini
expose_php = Off
```

2. Header di sicurezza aggiuntivo, accanto a FrameGuard:

```php
$response->headers->set('X-Content-Type-Options', 'nosniff');
```

3. CSP completa, da introdurre prima in sola segnalazione (`Content-Security-Policy-Report-Only`) e dopo aver tolto gli inline:

```text
default-src 'self'; script-src 'self' https://cdn.tiny.cloud; style-src 'self'; form-action 'self'; frame-ancestors 'self'
```

4. TinyMCE self-hosted a versione fissa, poi SRI (`integrity` + `crossorigin`) se resta un CDN.

## Verifica

- Il report ZAP completo è salvato e citato in Evidenze; i 14 avvisi sono tutti nella tabella con decisione.
- La scansione attiva non ha prodotto nuovi avvisi (0), coerente con le verifiche manuali delle challenge.
- Test automatico: `php artisan test --filter=Art24` controlla struttura, decisioni, motivi dei High, evidenze e assenza di valori sensibili.

## Limiti noti

- Scansione non autenticata: aree writer, revisor e admin non esplorate.
- Spider AJAX disattivato.
- Rate limit a 1 richiesta al secondo per non farsi bannare dal sito.
- Scansionato solo `cyber.blog`, non `internal.admin` né `internal.finance`.
- ZAP non trova vulnerabilità logiche (es. CH2, CH6, Policies): sono state verificate a mano nelle challenge.

## Evidenze

![ZAP 2.17.1 avviato](../img/bonus4-zap/prima-zap-avviato.png)

*ZAP 2.17.1 avviato.*

![Spider su cyber.blog](../img/bonus4-zap/prima-spider.png)

*Spider su cyber.blog: nessun 429, Tiny e internal.admin fuori scope.*

![Albero dei 14 avvisi](../img/bonus4-zap/prima-scansione-avvisi.png)

*Albero dei 14 avvisi della scansione.*

Report completo "Traditional HTML Report" esportato da ZAP: [zap-report.html](../img/bonus4-zap/zap-report.html)
