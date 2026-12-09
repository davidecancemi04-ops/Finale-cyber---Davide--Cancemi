<?php

use App\Http\Middleware\FrameGuard;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // CH1 - Applica il limiter globale (definito in AppServiceProvider come
        // 'global', 120 richieste/min per IP) a tutte le rotte del gruppo "web".
        // Le rotte possono aggiungere un limite piu' stretto: la ricerca usa
        // "throttle:search" (30/min) e i due contatori si sommano.
        $middleware->web(append: ['throttle:global']);
        // ART03 - Blocco IP di 10 minuti dopo 10 risposte 429 in un minuto.
        // In prepend: gira prima dei throttle, cosi' respinge subito gli IP bloccati
        // e vede (dopo $next) le 429 generate dai limiter per contarle.
        $middleware->web(prepend: [\App\Http\Middleware\BlockAbusiveIp::class]);
        // Bonus 2 - middleware GLOBALE: header anti-clickjacking anche su 404/419/429 e rotte fuori dal gruppo web.
        $middleware->append(FrameGuard::class);
        $middleware->alias([
            'admin' => App\Http\Middleware\UserIsAdmin::class,
            'revisor' => App\Http\Middleware\UserIsRevisor::class,
            'writer' => App\Http\Middleware\UserIsWriter::class,
            'admin.local'=> App\Http\Middleware\OnlyLocalAdmin::class
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
