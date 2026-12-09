# Challenge 5 - Stored XSS

> Progetto didattico di cyber security, da eseguire solo in locale. Non inserire chiavi, token o dati sensibili nelle evidenze.

## Scenario
Il blog Laravel "The Aulab Post" permette ai writer di creare articoli con l'editor TinyMCE. Prima della mitigazione:

- `ArticleController::store` e `ArticleController::update` salvavano il campo `body` **senza alcun filtro**;
- `resources/views/articles/show.blade.php` lo stampava grezzo con `<p>{!!$article->body!!}</p>`: la sintassi `{!! !!}` di Blade non esegue l'escape dell'HTML.

Rischio: **OWASP A03 - Injection (Cross-Site Scripting, variante stored)**. Il codice malevolo viene salvato nel database e viene eseguito nel browser di chiunque apra l'articolo, con i privilegi della vittima.

## Attacco
Eseguito in locale su `http://cyber.blog:8000`.

1. Un writer crea un articolo e, con **Burp Suite**, intercetta la `POST /articles/store` (multipart) - `prima-burp-originale.png`.
2. Nella richiesta intercettata aggiunge al campo `body` il payload `<script>alert('XSS')</script>` e inoltra - `prima-burp-modificata.png`.
3. L'articolo viene salvato col payload. Aprendolo, il browser esegue lo script e compare l'alert - `prima-alert.png`.

Perché è grave: lo script gira nel contesto del sito per **ogni** visitatore (compresi revisor e admin). Al posto dell'`alert` un attaccante potrebbe rubare la sessione, eseguire azioni a nome della vittima o alterare la pagina (defacement).

## Mitigazione
Due livelli di difesa: pulire l'HTML quando entra e pulire di nuovo quando esce. Il principio comune è l'elenco chiuso di tag e attributi ammessi: tutto il resto viene rimosso.

### 1. Sanitizzazione al salvataggio (ART14)
Aggiunta la dipendenza `mews/purifier` (HTMLPurifier) con il profilo `articles` in `config/purifier.php`: tag ammessi `p br strong em ul ol li a h2 h3 blockquote img`, schemi URL solo `http`, `https`, `mailto` (quindi `javascript:` è eliminato).

`config/purifier.php` (profilo `articles`):

```php
'articles' => [
    'HTML.Doctype'             => 'HTML 4.01 Transitional',
    'HTML.Allowed'             => 'p,br,strong,em,ul,ol,li,a[href],h2,h3,blockquote,img[src|alt]',
    'CSS.AllowedProperties'    => '',
    'AutoFormat.RemoveEmpty'   => false,
    'AutoFormat.AutoParagraph' => false,
    'URI.AllowedSchemes'       => ['http' => true, 'https' => true, 'mailto' => true],
],
```

`app/Http/Controllers/ArticleController.php`, usato in `store` e in `update` (`'body' => $this->cleanBody($request->body)`):

```php
private function cleanBody(string $body): string
{
    $clean = trim(Purifier::clean($body, 'articles'));
    if ($clean === '' || (trim(strip_tags($clean)) === '' && ! str_contains($clean, '<img'))) {
        throw ValidationException::withMessages(['body' => 'Il testo dell\'articolo non contiene contenuto valido.']);
    }
    return $clean;
}
```

Se dopo la pulizia il body è vuoto (era solo codice malevolo) si ottiene un errore di validazione.

### 2. Sanitizzazione alla visualizzazione (ART15)
Difesa in profondità: copre gli articoli già salvati prima di ART14 o inseriti direttamente nel database. In `resources/views/articles/show.blade.php`, `<p>{!!$article->body!!}</p>` diventa:

```blade
<div>{!! \Mews\Purifier\Facades\Purifier::clean($article->body, 'articles') !!}</div>
```

Il `<p>` è sostituito da `<div>` perché il body contiene già i propri paragrafi. Le liste e le anteprime degli articoli usano solo `{{ }}` (escape automatico).

## Verifica
Test automatici (tutti verdi):

- `tests/Feature/Art14HtmlSanitizeTest.php`
- `tests/Feature/Art15ViewSanitizeTest.php`

```
php artisan test --filter=Art1[45]
```

La suite completa passa (136 test OK).

Verifica manuale del 2026-12-09, ripetendo l'attacco:

1. **Dato già nel DB**: dopo gli screenshot "prima" il database era stato ricreato col seeder, quindi è stato inserito direttamente nel DB un articolo `prova-xss-db` con `<script>`, `<img onerror>` e un link `javascript:`. La pagina `/articles/show/prova-xss-db` mostra solo il testo: nessun alert, immagine senza `onerror`, link senza `href` - `dopo-alert-assente.png`.
2. **Attacco Burp ripetuto**: articolo "Prova XSS Burp dopo", richiesta inviata con lo script nel body - `dopo-burp-modificata.png`. L'articolo viene creato - `dopo-articolo-creato.png` - ma nel DB il body è solo `<p>Prova XSS Burp dopo</p>`. Aprendo la pagina non compare alcun alert - `dopo-alert-assente-burp.png`.

### Limiti noti
- Le immagini con URL `http`/`https` esterni sono ammesse: possono servire da pixel traccianti (non è XSS).
- Il test statico sui `{!! !!}` si basa su una parola chiave: non intercetta usi indiretti.
- La sanitizzazione non sostituisce una Content-Security-Policy, che al momento non è presente.

## Evidenze
Screenshot in `docs/img/ch5-stored-xss/`.

Prima della mitigazione:

- Richiesta `POST /articles/store` intercettata con Burp, originale.
  ![prima-burp-originale](../img/ch5-stored-xss/prima-burp-originale.png)
- Richiesta modificata: il campo `body` contiene lo script.
  ![prima-burp-modificata](../img/ch5-stored-xss/prima-burp-modificata.png)
- Aprendo l'articolo l'alert viene eseguito.
  ![prima-alert](../img/ch5-stored-xss/prima-alert.png)

Dopo la mitigazione:

- Articolo `prova-xss-db` inserito nel DB: nessun alert.
  ![dopo-alert-assente](../img/ch5-stored-xss/dopo-alert-assente.png)
- Richiesta Burp con lo script dopo la mitigazione.
  ![dopo-burp-modificata](../img/ch5-stored-xss/dopo-burp-modificata.png)
- Dopo il Forward l'articolo viene creato ("Articolo creato con successo"; non compare ancora in home perché è in attesa di revisione), ma nel database il body salvato è solo `<p>Prova XSS Burp dopo</p>`: lo script è stato rimosso.
  ![dopo-articolo-creato](../img/ch5-stored-xss/dopo-articolo-creato.png)
- Pagina dell'articolo Burp: nessun alert.
  ![dopo-alert-assente-burp](../img/ch5-stored-xss/dopo-alert-assente-burp.png)
