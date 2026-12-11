<?php

namespace App\Http\Middleware;

use App\Support\Platform;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Exige une session super admin authentifiée, MFA validée et non révoquée. */
class PlatformSession
{
    public function handle(Request $request, Closure $next)
    {
        $user = Auth::guard('web')->user();
        if (! $user || ! $request->session()->get('platform_mfa')) {
            return Platform::error('unauthenticated', 'Session requise.', 401);
        }
        if ($user->status !== 'active' || (int) $request->session()->get('sv') !== (int) $user->session_version || ! $user->platformMembership()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();

            return Platform::error('session_revoked', 'Session expirée ou révoquée.', 401);
        }

        return $next($request);
    }
}
