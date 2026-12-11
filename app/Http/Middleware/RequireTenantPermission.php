<?php

namespace App\Http\Middleware;

use App\Support\Platform;
use App\Support\Rbac;
use Closure;
use Illuminate\Http\Request;

class RequireTenantPermission
{
    public function handle(Request $request, Closure $next, string ...$perms)
    {
        $c = $request->attributes->get('tenant');
        $have = $c ? Rbac::permissionsOf($request->user(), 'tenant', $c->id) : [];
        foreach ($perms as $p) {
            if (! in_array($p, $have, true)) {
                return Platform::error('forbidden', 'Accès refusé : permission « '.$p.' » requise.', 403);
            }
        }

        return $next($request);
    }
}
