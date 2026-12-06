<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class UserIsRevisor
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if(Auth::user() && Auth::user()->is_revisor){
            return $next($request);
        }
        // CH3 - accesso negato all'area revisor (user_id null se anonimo); redirect invariato
        Log::channel('security')->warning('access.denied', ['user_id' => Auth::id(), 'route' => $request->path(), 'area' => 'revisor']);
        return redirect(route('homepage'))->with('alert', 'Not Authorized');
    }
}
