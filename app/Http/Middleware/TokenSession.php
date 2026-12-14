<?php

namespace App\Http\Middleware;

use App\Models\CourierProfile;
use App\Models\Membership;
use App\Models\MerchantOrganization;
use App\Support\MobileToken;
use App\Support\Platform;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Applications mobiles Expéditeur (« sender ») et Livreur (« courier ») : jeton porteur Sanctum à durée limitée,
 * capacité vérifiée à chaque requête. L'expéditeur agit pour lui-même, ou pour son organisation si le jeton
 * porte « merchant:<id> » et que son adhésion est active. Le livreur est dérivé du compte, jamais d'un identifiant envoyé.
 */
class TokenSession
{
    public function handle(Request $request, Closure $next, string $kind)
    {
        $user = Auth::guard('sanctum')->user();
        $token = $user?->currentAccessToken();
        if (! $user || ! $token || ! method_exists($token, 'can') || $user->status !== 'active') {
            return Platform::error('unauthenticated', 'Session requise.', 401);
        }
        if ($token->expires_at && $token->expires_at->isPast()) {
            $token->delete();

            return Platform::error('session_expired', 'Session expirée.', 401);
        }
        MobileToken::slide($token);
        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);
        if ($kind === 'courier') {
            $c = $token->can('courier') ? CourierProfile::where('user_id', $user->id)->first() : null;
            if (! $c) {
                return Platform::error('forbidden', 'Accès livreur requis.', 403);
            }
            $request->attributes->set('courier', $c);

            return $next($request);
        }
        if (! $token->can('sender')) {
            return Platform::error('forbidden', 'Accès refusé.', 403);
        }
        if (! $user->email_verified_at) {
            return Platform::error('email_unverified', 'Vérifiez d\'abord votre adresse e-mail.', 403);
        }
        $owner = ['customer', $user->id];
        $ability = collect($token->abilities)->first(fn ($a) => str_starts_with($a, 'merchant:'));
        if ($ability) {
            $mid = (int) substr($ability, 9);
            $ok = Membership::where(['user_id' => $user->id, 'scope' => 'merchant', 'scope_id' => $mid, 'status' => 'active'])->exists()
                && MerchantOrganization::whereKey($mid)->whereNotIn('status', ['rejected', 'suspended'])->exists();
            if ($ok) {
                $owner = ['merchant', $mid];
            }
        }
        $request->attributes->set('sender_owner', $owner);

        return $next($request);
    }
}
