<?php

namespace App\Http\Middleware;

use App\Models\DeliveryCompany;
use App\Models\Membership;
use App\Support\Platform;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Session d'administration tenant (D). Le tenant provient exclusivement du membership choisi à la connexion
 * et revérifié à chaque requête : actif, version de session, entreprise approuvée ou suspendue (mode continuité).
 */
class TenantSession
{
    public function handle(Request $request, Closure $next)
    {
        $user = Auth::guard('web')->user();
        $cid = $request->session()->get('tenant_id');
        if (! $user || ! $cid) {
            return Platform::error('unauthenticated', 'Session requise.', 401);
        }
        $m = Membership::where(['user_id' => $user->id, 'scope' => 'tenant', 'scope_id' => $cid, 'status' => 'active'])->with('role')->first();
        $company = DeliveryCompany::find($cid);
        if ($user->status !== 'active' || ! $m || ! $company || ! in_array($company->status, ['approved', 'suspended'], true)
            || (int) $request->session()->get('tenant_sv') !== (int) $user->session_version) {
            $request->session()->forget(['tenant_id', 'tenant_sv']);

            return Platform::error('session_revoked', 'Session expirée ou accès retiré.', 401);
        }
        $idle = (int) (\App\Support\Tenant::setting($company->id, 'security', 'session_minutes', 480)) * 60;
        $last = (int) $request->session()->get('tenant_seen', time());
        if (time() - $last > $idle) {
            $request->session()->forget(['tenant_id', 'tenant_sv', 'tenant_seen']);

            return Platform::error('session_expired', 'Session expirée après inactivité.', 401);
        }
        $request->session()->put('tenant_seen', time());
        $request->attributes->set('tenant', $company);
        $request->attributes->set('tenant_membership', $m);
        $request->attributes->set('tenant_role', $m->role->name);

        // Mode continuité : entreprise suspendue, lecture et missions déjà actives seulement.
        if ($company->status === 'suspended' && ! $request->isMethodSafe() && ! $request->is('api/v1/tenant/logout', 'api/v1/tenant/notifications/read')) {
            $allowed = $request->is('api/v1/tenant/missions/*/actions', 'api/v1/tenant/incidents/*', 'api/v1/tenant/tickets/*', 'api/v1/tenant/cod/*', 'api/v1/tenant/payouts/*', 'api/v1/tenant/refunds/*');
            if (! $allowed) {
                return Platform::error('company_suspended', 'Entreprise suspendue : seules les opérations de continuité sont autorisées.', 403);
            }
        }

        return $next($request);
    }
}
