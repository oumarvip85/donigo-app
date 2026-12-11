<?php

namespace App\Http\Middleware;

use App\Support\Platform;
use App\Support\Rbac;
use Closure;
use Illuminate\Http\Request;

class RequireMerchantPermission
{
    public function handle(Request $request, Closure $next, string ...$perms)
    {
        $o = $request->attributes->get('merchant');
        $have = $o ? Rbac::permissionsOf($request->user(), 'merchant', $o->id) : [];
        foreach ($perms as $p) {
            if (! in_array($p, $have, true)) {
                return Platform::error('forbidden', 'Accès refusé : permission « '.$p.' » requise.', 403);
            }
        }

        return $next($request);
    }
}
