<?php

namespace App\Http\Middleware;

use App\Models\DeliveryCompany;
use App\Models\Membership;
use App\Models\User;
use App\Support\MobileToken;
use App\Support\Platform;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Session d'administration tenant (D). Le tenant provient exclusivement du membership choisi à la connexion
 * et revérifié à chaque requête : actif, version de session, entreprise approuvée ou suspendue (mode continuité).
 */
class TenantSession
{
    public function handle(Request $request, Closure $next)
    {
        // Application mobile Entreprise : jeton porteur « tenant:<id> » + « sv:<version> », sans session.
        $mobile = ! $request->hasSession();
        if ($mobile) {
            // jeton porteur uniquement (jamais de repli sur un cookie de session)
            $token = $request->bearerToken() ? PersonalAccessToken::findToken($request->bearerToken()) : null;
            $user = $token?->tokenable instanceof User ? $token->tokenable : null;
            $user?->withAccessToken($token);
            $abilities = $token ? (array) $token->abilities : [];
            $cid = (int) substr((string) collect($abilities)->first(fn ($a) => str_starts_with($a, 'tenant:')), 7);
            $sv = (int) substr((string) collect($abilities)->first(fn ($a) => str_starts_with($a, 'sv:')), 3);
            if (! $user || ! $token || ! $cid) {
                return Platform::error('unauthenticated', 'Session requise.', 401);
            }
            if ($token->expires_at && $token->expires_at->isPast()) {
                $token->delete();

                return Platform::error('session_expired', 'Session expirée.', 401);
            }
            MobileToken::slide($token);
            Auth::setUser($user);
            $request->setUserResolver(fn () => $user);
        } else {
            $user = Auth::guard('web')->user();
            $cid = $request->session()->get('tenant_id');
            $sv = (int) $request->session()->get('tenant_sv');
            if (! $user || ! $cid) {
                return Platform::error('unauthenticated', 'Session requise.', 401);
            }
        }
        $m = Membership::where(['user_id' => $user->id, 'scope' => 'tenant', 'scope_id' => $cid, 'status' => 'active'])->with('role')->first();
        $company = DeliveryCompany::find($cid);
        if ($user->status !== 'active' || ! $m || ! $company || ! in_array($company->status, ['approved', 'suspended'], true)
            || $sv !== (int) $user->session_version) {
            if ($mobile) {
                $user->currentAccessToken()->delete();
            } else {
                $request->session()->forget(['tenant_id', 'tenant_sv']);
            }

            return Platform::error('session_revoked', 'Session expirée ou accès retiré.', 401);
        }
        if (! $mobile) {
            $idle = (int) (Tenant::setting($company->id, 'security', 'session_minutes', 480)) * 60;
            $last = (int) $request->session()->get('tenant_seen', time());
            if (time() - $last > $idle) {
                $request->session()->forget(['tenant_id', 'tenant_sv', 'tenant_seen']);

                return Platform::error('session_expired', 'Session expirée après inactivité.', 401);
            }
            $request->session()->put('tenant_seen', time());
        }
        $request->attributes->set('tenant', $company);
        $request->attributes->set('tenant_membership', $m);
        $request->attributes->set('tenant_role', $m->role->name);

        // Mode continuité : entreprise suspendue, lecture et missions déjà actives seulement.
        if ($company->status === 'suspended' && ! $request->isMethodSafe() && ! $request->is('api/v1/tenant/logout', 'api/v1/tenant/notifications/read', 'api/v1/mobile/tenant/logout', 'api/v1/mobile/tenant/notifications/read')) {
            $p = $mobile ? 'api/v1/mobile/tenant/' : 'api/v1/tenant/';
            $allowed = $request->is($p.'missions/*/actions', $p.'incidents/*', $p.'tickets/*', $p.'cod/*', $p.'payouts/*', $p.'refunds/*', $p.'token/refresh');
            if (! $allowed) {
                return Platform::error('company_suspended', 'Entreprise suspendue : seules les opérations de continuité sont autorisées.', 403);
            }
        }

        return $next($request);
    }
}
