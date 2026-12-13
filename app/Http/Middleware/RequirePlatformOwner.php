<?php

namespace App\Http\Middleware;

use App\Support\Platform;
use Closure;
use Illuminate\Http\Request;

/** D51 : réservé au super administrateur (rôle système « owner » de la plateforme), sans délégation possible. */
class RequirePlatformOwner
{
    public function handle(Request $request, Closure $next)
    {
        $u = $request->user();
        if (! $u || $u->status !== 'active' || $u->platformMembership()?->role?->key !== 'owner') {
            return Platform::error('forbidden', 'Accès réservé au super administrateur.', 403);
        }

        return $next($request);
    }
}
