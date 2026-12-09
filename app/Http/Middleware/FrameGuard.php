<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class FrameGuard
{
    /**
     * Bonus 2 - anti-clickjacking: impedisce che il sito venga incorniciato
     * (iframe/frame/object) da altri siti.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Bonus 2 - set() (non ->header()) cosi' funziona anche su risposte stream/download
        // e sovrascrive eventuali valori piu' permissivi impostati altrove.
        $response->headers->set('X-Frame-Options', 'DENY');
        // Bonus 2 - nella CSP solo frame-ancestors: niente default-src/script-src,
        // altrimenti si romperebbero TinyMCE (cdn.tiny.cloud), Vite e Livewire.
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'self'");

        return $response;
    }
}
