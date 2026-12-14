<?php

namespace App\Http\Middleware;

use App\Models\Membership;
use App\Models\MerchantOrganization;
use App\Support\MobileToken;
use App\Support\Platform;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Application commerçant (B) : jeton porteur Sanctum à durée courte. L'organisation provient de la capacité
 * « merchant:<id> » du jeton, revérifiée à chaque requête contre un membership actif. Le mode « onboarding »
 * (inscription B19 avant création de l'organisation) n'ouvre que les routes d'inscription.
 */
class MerchantSession
{
    public function handle(Request $request, Closure $next, string $mode = 'org')
    {
        $user = Auth::guard('sanctum')->user();
        $token = $user?->currentAccessToken();
        if (! $user || ! $token || ! method_exists($token, 'can') || $user->status !== 'active') {
            return Platform::error('unauthenticated', 'Session requise.', 401);
        }
        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);
        if ($token->expires_at && $token->expires_at->isPast()) {
            $token->delete();

            return Platform::error('session_expired', 'Session expirée.', 401);
        }
        MobileToken::slide($token);
        $orgAbility = collect($token->abilities)->first(fn ($a) => str_starts_with($a, 'merchant:'));
        if ($mode === 'onboarding') {
            if (! $orgAbility && ! $token->can('onboarding')) {
                return Platform::error('forbidden', 'Accès refusé.', 403);
            }
            if ($orgAbility) {
                $this->bind($request, (int) substr($orgAbility, 9), $user);
            }

            return $next($request);
        }
        if (! $orgAbility) {
            return Platform::error('onboarding_required', 'Inscription professionnelle à terminer.', 403);
        }
        if (! $this->bind($request, (int) substr($orgAbility, 9), $user)) {
            $token->delete();

            return Platform::error('session_revoked', 'Accès retiré ou session révoquée.', 401);
        }
        $org = $request->attributes->get('merchant');
        if ($org->status === 'suspended' && ! $request->isMethodSafe() && ! $request->is('api/v1/merchant/logout', 'api/v1/merchant/notifications/read', 'api/v1/merchant/tickets*')) {
            return Platform::error('merchant_suspended', 'Compte professionnel suspendu : consultation et assistance uniquement.', 403);
        }

        return $next($request);
    }

    private function bind(Request $request, int $mid, $user): bool
    {
        $m = Membership::where(['user_id' => $user->id, 'scope' => 'merchant', 'scope_id' => $mid, 'status' => 'active'])->with('role')->first();
        $org = MerchantOrganization::find($mid);
        if (! $m || ! $org || $org->status === 'rejected') {
            return false;
        }
        $request->attributes->set('merchant', $org);
        $request->attributes->set('merchant_membership', $m);
        $request->attributes->set('merchant_role', $m->role?->name);

        return true;
    }
}
