<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Depuis les ligues, un compte connecté peut être un simple joueur : la
// gestion des tournois, joueurs, saisons et comptes reste aux admins.
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->is_admin, 403, 'Réservé aux admins.');

        return $next($request);
    }
}
