<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * CH1 / ART03 - Blocco temporaneo per IP.
 *
 * Il rate limiter (ART02) frena un singolo flood, ma chi continua a battere
 * dopo il 429 pesa comunque sul server. Qui un IP che prende 10 risposte 429
 * in 60 secondi viene bloccato per 10 minuti su TUTTE le rotte web.
 *
 * Va registrato PRIMA dei throttle: cosi' un IP bloccato viene respinto subito,
 * senza consumare i contatori dei limiter ne' arrivare ai controller.
 */
class BlockAbusiveIp
{
    private const MAX_429 = 10;         // risposte 429 che fanno scattare il blocco
    private const WINDOW_SECONDS = 60;  // finestra di conteggio
    private const BLOCK_SECONDS = 600;  // durata del blocco (10 minuti)

    public function handle(Request $request, Closure $next): Response
    {
        $ip = (string) $request->ip();
        $blockKey = "ip-block:{$ip}";

        // (a) IP gia' bloccato: 429 immediato con i secondi residui.
        // Salviamo la scadenza assoluta una sola volta: le richieste fatte durante
        // il blocco NON la modificano, quindi il blocco non si allunga mai.
        // Questo ritorno avviene prima del conteggio: le 429 date dal blocco
        // non vengono ricontate.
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
                // Nel log solo l'IP: nessun altro dato dell'utente.
                Log::channel('security')->warning('ip.blocked', ['ip' => $ip, 'seconds' => self::BLOCK_SECONDS]);
            }
        }

        return $response;
    }
}
