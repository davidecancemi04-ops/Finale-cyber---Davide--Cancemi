<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\LogRecord;
use Throwable;

/**
 * Tap del canale di log "security" (ART07, SEC03).
 *
 * Viene eseguito alla creazione del canale e aggiunge ad ogni riga un
 * processor che:
 *  1. arricchisce il record con l'IP della richiesta e l'id dell'utente
 *     autenticato (null se anonimo: non si inventa mai un id);
 *  2. oscura i valori delle chiavi sensibili (password, token, api key,
 *     dati finanziari...) anche se annidate e con maiuscole/minuscole diverse,
 *     cosi' nessun segreto finisce nel file di log.
 */
class SecurityLogTap
{
    /** Valore scritto al posto dei dati sensibili. */
    private const MASK = '[REDACTED]';

    /** Profondita' massima di visita del context (protegge da strutture enormi o cicliche). */
    private const MAX_DEPTH = 8;

    /**
     * Frammenti che, se contenuti nel nome della chiave (case-insensitive),
     * la rendono sensibile. "token" copre _token e remember_token,
     * "pass" copre password*, "card" copre card/carta_credito, ecc.
     */
    private const SENSITIVE_FRAGMENTS = [
        'pass', 'pwd', 'token', 'api_key', 'apikey', 'api-key', 'secret',
        'iban', 'card', 'carta', 'cvv', 'cvc', 'importo', 'amount',
        'saldo', 'balance', 'conto_corrente', 'numero_conto', 'account_number', 'authorization', 'cookie',
    ];

    public function __invoke(Logger $logger): void
    {
        // Il processor va sul Logger Monolog (non sugli handler): pushProcessor fa
        // array_unshift, quindi l'ultimo registrato gira per primo. Il tap viene
        // eseguito dopo la creazione del canale, percio' il nostro processor gira
        // PRIMA di PsrLogMessageProcessor (replace_placeholders) e il context e'
        // gia' oscurato quando i segnaposto {chiave} vengono sostituiti nel messaggio.
        $logger->getLogger()->pushProcessor(fn (LogRecord $record) => $this->process($record));
    }

    private function process(LogRecord $record): LogRecord
    {
        return $record->with(
            // CR/LF -> spazio: impedisce righe di log false (log injection)
            message: str_replace(["\r\n", "\r", "\n"], ' ', $record->message),
            context: $this->sanitize($record->context, 0),
            extra: $this->sanitize($record->extra, 0) + $this->requestInfo(),
        );
    }

    /** IP e id utente; qualsiasi errore (es. nessuna richiesta in console) da' null, mai un crash. */
    private function requestInfo(): array
    {
        $ip = null;
        $userId = null;

        try {
            $ip = request()?->ip();
        } catch (Throwable) {
            // nessuna richiesta disponibile: ip resta null
        }

        try {
            $userId = auth()->id();
        } catch (Throwable) {
            // guard non disponibile: utente anonimo
        }

        return ['ip' => $ip, 'user_id' => $userId];
    }

    private function sanitize(array $data, int $depth): array
    {
        $out = [];

        foreach ($data as $key => $value) {
            if ($this->isSensitiveKey($key)) {
                $out[$key] = self::MASK;
            } elseif ($depth >= self::MAX_DEPTH) {
                $out[$key] = self::MASK; // oltre il limite non si rischia di far passare nulla
            } elseif (is_array($value)) {
                $out[$key] = $this->sanitize($value, $depth + 1);
            } elseif ($value instanceof Throwable) {
                // il messaggio di un'eccezione puo' contenere dati sensibili: si tiene solo la classe
                $out[$key] = get_class($value);
            } elseif (is_object($value)) {
                $out[$key] = get_class($value);
            } elseif (is_resource($value)) {
                $out[$key] = 'resource';
            } elseif (is_string($value)) {
                // CR/LF -> spazio anche nei valori (es. email del login fallito): niente log injection
                $out[$key] = str_replace(["\r\n", "\r", "\n"], ' ', $value);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private function isSensitiveKey(int|string $key): bool
    {
        if (is_int($key)) {
            return false;
        }

        $key = strtolower($key);
        foreach (self::SENSITIVE_FRAGMENTS as $fragment) {
            if (str_contains($key, $fragment)) {
                return true;
            }
        }

        return false;
    }
}
