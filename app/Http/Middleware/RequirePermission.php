<?php

namespace App\Http\Middleware;

use App\Support\Platform;
use Closure;
use Illuminate\Http\Request;

class RequirePermission
{
    public function handle(Request $request, Closure $next, string ...$perms)
    {
        $user = $request->user();
        $have = $user ? $user->permissionsFor('platform') : [];
        foreach ($perms as $p) {
            if (! in_array($p, $have, true)) {
                return Platform::error('forbidden', 'Accès refusé : permission « '.$p.' » requise.', 403);
            }
        }

        return $next($request);
    }
}
