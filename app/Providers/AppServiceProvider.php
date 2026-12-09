<?php

namespace App\Providers;

use App\Models\Article;
use App\Models\Category;
use App\Policies\ArticlePolicy;
use Illuminate\Support\Facades\Gate;
use App\Models\Tag;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // CH1 - Rate limiting contro i Denial of Service.
        // Definiamo due limiter nominati, usati poi col middleware "throttle:<nome>".
        // La chiave e' $request->ip(): ogni IP ha il suo contatore, cosi' un IP che
        // abusa non blocca gli altri utenti. Superata la soglia Laravel risponde
        // automaticamente 429 (Too Many Requests) con l'header Retry-After.

        // Limiter stretto sulla ricerca pubblica (bersaglio tipico di un flood):
        // 30 richieste al minuto per IP. La 31esima nello stesso minuto riceve 429.
        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));

        // Limiter globale su tutte le rotte web: 30 e' troppo stretto per l'intero
        // sito, quindi qui la soglia e' piu' alta (120/min per IP). Frena un attacco
        // spalmato su molte rotte diverse senza penalizzare la navigazione normale.
        RateLimiter::for('global', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));

        // CH3 - log eventi di autenticazione (login, login fallito, registrazione, logout)
        Event::subscribe(\App\Listeners\SecurityEventSubscriber::class);

        // Bonus 5 - registrazione esplicita della policy sugli articoli (SEC11)
        Gate::policy(Article::class, ArticlePolicy::class);

        if(Schema::hasTable('categories')){
            $categories = Category::all();
            View::share(['categories' => $categories]);
        }
        if(Schema::hasTable('tags')){
            $tags = Tag::all();
            View::share(['tags' => $tags]);
        }
    }
}
