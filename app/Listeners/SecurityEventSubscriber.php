<?php

namespace App\Listeners;

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Registered;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Log;

/**
 * CH3 (ART08) - Registra sul canale "security" gli eventi di autenticazione.
 *
 * Si aggancia agli eventi che Laravel/Fortify emettono gia': cosi' non si
 * tocca il flusso di login/registrazione. I dati vanno nel context (mai nel
 * messaggio) e non si loggano mai password o token (SEC03): per il login
 * fallito si prende SOLO l'email tentata, mai l'intero array credenziali.
 */
class SecurityEventSubscriber
{
    public function onLogin(Login $event): void
    {
        Log::channel('security')->info('auth.login', ['user_id' => $event->user?->getAuthIdentifier()]);
    }

    public function onFailed(Failed $event): void
    {
        // L'email puo' non essere una stringa (es. email[]=a) o mancare: non si inventa nulla.
        $email = $event->credentials['email'] ?? null;

        Log::channel('security')->warning('auth.login_failed', [
            'email' => is_string($email) ? $email : null,
        ]);
    }

    public function onRegistered(Registered $event): void
    {
        Log::channel('security')->info('auth.register', ['user_id' => $event->user?->getAuthIdentifier()]);
    }

    public function onLogout(Logout $event): void
    {
        // Con sessione scaduta l'utente puo' essere null: si logga null, non un id inventato.
        Log::channel('security')->info('auth.logout', ['user_id' => $event->user?->getAuthIdentifier()]);
    }

    /** Collega ogni evento Laravel al metodo corrispondente. */
    public function subscribe(Dispatcher $events): array
    {
        return [
            Login::class => 'onLogin',
            Failed::class => 'onFailed',
            Registered::class => 'onRegistered',
            Logout::class => 'onLogout',
        ];
    }
}
