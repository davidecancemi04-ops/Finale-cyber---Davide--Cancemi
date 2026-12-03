# Challenge 2 - Operazioni critiche in GET (CSRF)

> Segnaposto: compilare seguendo `docs/TEMPLATE.md` (Scenario, Attacco, Mitigazione, Verifica, Evidenze).

## Nota same_site

session.same_site resta lax (config/session.php, `SESSION_SAME_SITE` non impostato) e non viene peggiorato. Lax da' una protezione solo parziale: blocca cookie su richieste cross-site in background (img, AJAX, form POST), ma non sulla navigazione di primo livello. La difesa vera e' cambiare le rotte da GET a PATCH con token CSRF (419 senza token, 405 su GET).

