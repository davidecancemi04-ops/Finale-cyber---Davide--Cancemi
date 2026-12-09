# Bonus 3 - Analisi ricerca full text con Scout

## Scenario
La pagina `GET /articles/search` (route `articles.search`, middleware `throttle:search`, 30 richieste/min per IP) permette di cercare tra gli articoli accettati. L'input dell'utente (`query`) è l'unico dato controllato dall'attaccante ed è mostrato anche nella pagina ("Articles about: ...").

La ricerca è fatta con Laravel Scout (trait `Laravel\Scout\Searchable` in `app/Models/Article.php`, `toSearchableArray` alla riga 30). Il driver è TNTSearch: `config/scout.php:19` usa `env('SCOUT_DRIVER', 'tntsearch')` e nel `.env` non c'è `SCOUT_DRIVER`, quindi vale il default.

Rischio analizzato: SQL injection tramite il campo di ricerca (SEC12).

## Attacco
Ricerca con payload classico di SQL injection: `' OR 1=1 --`. Se la query fosse concatenata in una `WHERE ... LIKE '%...%'` il payload restituirebbe tutti gli articoli o genererebbe un errore SQL. Altri input provati nei test: `'`, `"`, `%`, `_`, `--`, `; DROP TABLE articles; --`, stringa vuota, query mancante, parola di 5000 caratteri.

Esito: pagina 200 "Articles about: ' OR 1=1 --", nessun risultato, nessun errore SQL (vedi Evidenze). Nessuna correzione è stata necessaria: il codice è già sicuro.

## Mitigazione
Questo bonus è un'analisi: la mitigazione è già presente nel design del codice. Il codice di ricerca (`app/Http/Controllers/ArticleController.php`, righe 196-200):

```php
public function articleSearch(Request $request){
    $query = $request->input('query');
    $articles = Article::search($query)->where('is_accepted', true)->orderBy('created_at', 'desc')->get();
    return view('articles.search-index', compact('articles', 'query'));
}
```

Perché è sicuro (verificato leggendo `vendor/teamtnt/laravel-scout-tntsearch-driver/src/Engines/TNTSearchEngine.php`):

1. **La stringa utente non arriva a MySQL.** `performSearch()` (righe 152-189) passa `$builder->query` a `$this->tnt->search($builder->query, $limit)` (riga 181): TNTSearch tokenizza il testo e lo cerca nel proprio indice su file (`storage/articles.index`, SQLite interno), non nella tabella `articles` di MySQL. Apici, `%`, `--` sono solo caratteri che il tokenizzatore scarta o tratta come testo.
2. **Il risultato è un elenco di id.** Il motore restituisce solo gli id dei documenti trovati. `map()` (righe 195-235) carica i modelli da MySQL con Eloquent: `$builder->whereIn($model->getQualifiedKeyName(), $keys)` (riga 209). Gli id sono valori numerici prodotti dall'indice, non input dell'utente, e `whereIn` usa binding PDO (prepared statement).
3. **Il filtro `where('is_accepted', true)` non è SQL concatenato.** Scout lo memorizza in `$builder->wheres`; il driver lo applica in `getBuilder()` (righe 277-288) tramite `applyWheres()` (righe ~427-438) con `$builder->where($key, $value)` di Eloquent, quindi con binding. Lo stesso vale per `orderBy` (`applyOrders()`).
4. **Nessun SQL raw nel codice applicativo (`app/`).** Il driver in `vendor` usa `DB::raw` solo nel caricamento lazy (`TNTSearchEngine.php:359`), senza input dell'utente. Verifica con grep (nessun risultato):

```
grep -rnE "DB::raw|whereRaw|selectRaw|orderByRaw|DB::select|DB::statement" app/
```

Nota: l'input è riflesso nella vista come `$query`, quindi la sua protezione da XSS dipende dall'escape di Blade (fuori perimetro di questo bonus).

## Verifica
Test automatici in `tests/Feature/Art23ScoutSearchTest.php` (SEC12):

- ricerche con `'`, `"`, `%`, `_`, `--`, `' OR 1=1 --`, `; DROP TABLE articles; --`, un mix di caratteri, parola molto lunga e stringa vuota: tutte 200, senza `SQLSTATE` né `QueryException` nella pagina;
- query mancante: 200;
- dopo i payload la tabella `articles` esiste ancora;
- un articolo accettato con titolo noto viene trovato cercandolo, uno non accettato no (il test usa l'indice TNTSearch reale e lo ripulisce con `unsearchable()`);
- test sul sorgente: in `app/` nessun `DB::raw`, `DB::select`, `DB::statement`, `whereRaw`, `selectRaw`, `orderByRaw`, `havingRaw`, `groupByRaw`, `fromRaw`; nel controller la ricerca usa `Article::search($query)->where('is_accepted', true)` senza concatenazioni.

Test sulla nota: `tests/Feature/Art23DocsTest.php`. Comando: `php artisan test --filter=Art23`.

### Limiti noti
- Se in futuro si passasse a un driver Scout basato su database (`database`) o si usasse `Article::search(...)->query(fn ($q) => $q->whereRaw(...))` con input utente, l'analisi andrebbe rifatta.
- La richiesta `?query[]=x` (parametro array) provoca un errore 500 invece di una risposta gestita: non è SQL injection ma una mancata validazione del tipo di `query`. Correzione consigliata (non applicata, fuori perimetro del bonus): validare `query` come stringa nel controller.
- Il rate limit `search` (30/min per IP) limita l'enumerazione ma non è un controllo contro la SQL injection.

## Evidenze
Screenshot in `docs/img/bonus3-scout/`. Ricerca di `' OR 1=1 --` sul codice esistente: nessuna modifica è stata necessaria.

- Input della ricerca con il payload.
  ![prima-sqli-input](../img/bonus3-scout/prima-sqli-input.png)
- Risultato: pagina 200 "Articles about: ' OR 1=1 --", nessun articolo, nessun errore.
  ![prima-sqli-risultato](../img/bonus3-scout/prima-sqli-risultato.png)
