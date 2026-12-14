<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\DeliveryCompany;
use App\Models\InboxNotification;
use App\Models\Membership;
use App\Models\User;
use App\Support\MobileToken;
use App\Support\Platform;
use App\Support\Rbac;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/** D01 — connexion administration tenant ; choix du membership si plusieurs entreprises. */
class AuthController extends Controller
{
    private function memberships(User $u)
    {
        return Membership::where(['user_id' => $u->id, 'scope' => 'tenant', 'status' => 'active'])->with('role')->get()
            ->map(fn ($m) => [$m, DeliveryCompany::find($m->scope_id)])
            ->filter(fn ($x) => $x[1] && in_array($x[1]->status, ['approved', 'suspended'], true))->values();
    }

    public function login(Request $r)
    {
        $d = $r->validate(['email' => 'required|email|max:190', 'password' => 'required|string|max:200', 'remember' => 'boolean']);
        $key = 'tlogin:'.$r->ip();
        if (RateLimiter::tooManyAttempts($key, 20)) {
            return Platform::error('rate_limited', 'Trop de tentatives, réessayez dans quelques minutes.', 429);
        }
        RateLimiter::hit($key, 600);
        $generic = fn () => Platform::error('invalid_credentials', 'Identifiants incorrects ou compte non autorisé.', 422);
        $user = User::where('email', mb_strtolower($d['email']))->first();
        if ($user && $user->locked_until && $user->locked_until->isFuture()) {
            return Platform::error('account_locked', 'Compte temporairement verrouillé après plusieurs échecs. Réessayez plus tard.', 423);
        }
        if (! $user || ! Hash::check($d['password'], $user->password)) {
            if ($user) {
                $user->failed_logins++;
                if ($user->failed_logins >= 5) {
                    $user->locked_until = now()->addMinutes(15);
                    $user->failed_logins = 0;
                }
                $user->save();
                Platform::audit($user, 'tenant.login_failed', 'user', $user->public_id, outcome: 'failure', role: '—');
            }

            return $generic();
        }
        $list = $user->status === 'active' ? $this->memberships($user) : collect();
        if ($list->isEmpty() && $user->status === 'active' && ($app = ApplicationController::pendingFor($user))) {
            // candidature en ligne non approuvée : espace candidature uniquement, aucun accès à la gestion
            $user->failed_logins = 0;
            $user->save();
            app(ApplicationController::class)->open($r, $user, $app);
            Platform::audit($user, 'partner.application_login', 'user', $user->public_id, companyId: $app->id, role: '—');

            return response()->json(['step' => 'application', 'status' => $app->status]);
        }
        if ($list->isEmpty()) {
            Platform::audit($user, 'tenant.login_refused_scope', 'user', $user->public_id, outcome: 'failure', role: '—');

            return $generic();
        }
        $r->session()->regenerate();
        $r->session()->forget(['platform_mfa', 'sv', 'tenant_id', 'tenant_sv', 'applicant']);
        $user->failed_logins = 0;
        $user->save();
        if ($list->count() === 1) {
            return $this->open($r, $user, $list[0][1], (bool) ($d['remember'] ?? false));
        }
        $r->session()->put('tenant_pending', ['uid' => $user->id, 'at' => now()->timestamp, 'remember' => (bool) ($d['remember'] ?? false)]);

        return response()->json(['step' => 'select', 'companies' => $list->map(fn ($x) => ['id' => $x[1]->public_id, 'name' => $x[1]->trade_name, 'role' => $x[0]->role->name, 'status' => $x[1]->status])]);
    }

    public function select(Request $r)
    {
        $d = $r->validate(['company' => 'required|string|max:64']);
        $p = $r->session()->get('tenant_pending');
        $user = $p && now()->timestamp - $p['at'] < 300 ? User::find($p['uid']) : (Auth::guard('web')->user() && $r->session()->get('tenant_id') ? Auth::guard('web')->user() : null);
        if (! $user) {
            return Platform::error('selection_expired', 'Étape expirée. Reconnectez-vous.', 422);
        }
        $x = $this->memberships($user)->first(fn ($x) => $x[1]->public_id === $d['company']);
        if (! $x) {
            return Platform::error('forbidden', 'Entreprise non autorisée pour ce compte.', 403);
        }
        $r->session()->forget('tenant_pending');

        return $this->open($r, $user, $x[1], (bool) ($p['remember'] ?? false));
    }

    private function open(Request $r, User $user, DeliveryCompany $c, bool $remember)
    {
        Auth::guard('web')->login($user, $remember);
        $r->session()->regenerate();
        $r->session()->put(['tenant_id' => $c->id, 'tenant_sv' => $user->session_version, 'tenant_seen' => time()]);
        $user->last_login_at = now();
        $user->save();
        $r->attributes->set('tenant', $c);
        Platform::audit($user, 'tenant.login', 'user', $user->public_id, companyId: $c->id, role: Membership::where(['user_id' => $user->id, 'scope' => 'tenant', 'scope_id' => $c->id])->first()?->role?->name);

        return response()->json(['user' => $this->me($user, $c)]);
    }

    // ---------- Application mobile Entreprise : jetons porteurs ----------

    private const TOKEN_HOURS = 72;

    /** Vérifie e-mail + mot de passe avec la même politique de verrouillage que la console ; null si refusé. */
    private function checkCredentials(Request $r, array $d): User|JsonResponse
    {
        $key = 'tlogin:'.$r->ip();
        if (RateLimiter::tooManyAttempts($key, 20)) {
            return Platform::error('rate_limited', 'Trop de tentatives, réessayez dans quelques minutes.', 429);
        }
        RateLimiter::hit($key, 600);
        $user = User::where('email', mb_strtolower($d['email']))->first();
        if ($user && $user->locked_until && $user->locked_until->isFuture()) {
            return Platform::error('account_locked', 'Compte temporairement verrouillé après plusieurs échecs. Réessayez plus tard.', 423);
        }
        if (! $user || ! Hash::check($d['password'], $user->password)) {
            if ($user) {
                $user->failed_logins++;
                if ($user->failed_logins >= 5) {
                    $user->locked_until = now()->addMinutes(15);
                    $user->failed_logins = 0;
                }
                $user->save();
                Platform::audit($user, 'tenant.login_failed', 'user', $user->public_id, outcome: 'failure', role: '—');
            }

            return Platform::error('invalid_credentials', 'Identifiants incorrects ou compte non autorisé.', 422);
        }

        return $user;
    }

    private function issue(Request $r, User $user, DeliveryCompany $c, string $device)
    {
        $user->failed_logins = 0;
        $user->last_login_at = now();
        $user->save();
        $t = $user->createToken('d:'.mb_substr($device, 0, 60), ['tenant:'.$c->id, 'sv:'.$user->session_version], MobileToken::expiry($device, self::TOKEN_HOURS));
        Platform::audit($user, 'tenant.login', 'user', $user->public_id, companyId: $c->id, role: Membership::where(['user_id' => $user->id, 'scope' => 'tenant', 'scope_id' => $c->id])->first()?->role?->name);

        return response()->json(['token' => ['value' => $t->plainTextToken, 'expires_at' => $t->accessToken->expires_at], 'user' => $this->me($user, $c)]);
    }

    public function tokenLogin(Request $r)
    {
        $d = $r->validate(['email' => 'required|email|max:190', 'password' => 'required|string|max:200', 'device' => 'nullable|string|max:80']);
        $user = $this->checkCredentials($r, $d);
        if (! $user instanceof User) {
            return $user;
        }
        $list = $user->status === 'active' ? $this->memberships($user) : collect();
        if ($list->isEmpty() && $user->status === 'active' && ApplicationController::pendingFor($user)) {
            return Platform::error('application_pending', 'Votre candidature est en cours d\'examen : suivez-la depuis l\'espace web des entreprises.', 403);
        }
        if ($list->isEmpty()) {
            Platform::audit($user, 'tenant.login_refused_scope', 'user', $user->public_id, outcome: 'failure', role: '—');

            return Platform::error('invalid_credentials', 'Identifiants incorrects ou compte non autorisé.', 422);
        }
        if ($list->count() === 1) {
            return $this->issue($r, $user, $list[0][1], (string) ($d['device'] ?? 'mobile'));
        }
        $ticket = Crypt::encryptString(json_encode(['uid' => $user->id, 'at' => now()->timestamp, 'device' => (string) ($d['device'] ?? 'mobile')]));

        return response()->json(['step' => 'select', 'ticket' => $ticket, 'companies' => $list->map(fn ($x) => ['id' => $x[1]->public_id, 'name' => $x[1]->trade_name, 'role' => $x[0]->role->name, 'status' => $x[1]->status])]);
    }

    public function tokenSelect(Request $r)
    {
        $d = $r->validate(['ticket' => 'required|string|max:2000', 'company' => 'required|string|max:64']);
        try {
            $t = json_decode(Crypt::decryptString($d['ticket']), true);
        } catch (\Throwable) {
            $t = null;
        }
        $user = is_array($t) && now()->timestamp - (int) $t['at'] < 300 ? User::find($t['uid']) : null;
        if (! $user || $user->status !== 'active') {
            return Platform::error('selection_expired', 'Étape expirée. Reconnectez-vous.', 422);
        }
        $x = $this->memberships($user)->first(fn ($x) => $x[1]->public_id === $d['company']);
        if (! $x) {
            return Platform::error('forbidden', 'Entreprise non autorisée pour ce compte.', 403);
        }

        return $this->issue($r, $user, $x[1], (string) $t['device']);
    }

    /** Rotation : nouveau jeton pour la même entreprise, l'ancien expire 10 min plus tard. */
    public function tokenRefresh(Request $r)
    {
        $old = $r->user()->currentAccessToken();
        $c = Tenant::company($r);
        $t = $r->user()->createToken($old->name, ['tenant:'.$c->id, 'sv:'.$r->user()->session_version], MobileToken::expiry(substr($old->name, 2), self::TOKEN_HOURS));
        // l'ancien jeton reste valable 10 min : une réponse perdue (réseau coupé) ne déconnecte pas
        $old->forceFill(['expires_at' => now()->addMinutes(10)])->save();

        return response()->json(['token' => ['value' => $t->plainTextToken, 'expires_at' => $t->accessToken->expires_at]]);
    }

    public function show(Request $r)
    {
        return response()->json(['user' => $this->me($r->user(), Tenant::company($r))]);
    }

    public function logout(Request $r)
    {
        Tenant::audit($r, 'tenant.logout', 'user', $r->user()->public_id);
        if (! $r->hasSession()) {
            $r->user()->currentAccessToken()->delete();

            return response()->json(['ok' => true]);
        }
        Auth::guard('web')->logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    public function notifications(Request $r)
    {
        $q = InboxNotification::where('user_id', $r->user()->id)->where(fn ($w) => $w->whereNull('link')->orWhere('link', 'not like', 'b:%'));

        return response()->json(['unread' => (clone $q)->whereNull('read_at')->count(), 'data' => $q->latest('id')->limit(20)->get(['id', 'type', 'title', 'body', 'link', 'read_at', 'created_at'])]);
    }

    public function readNotifications(Request $r)
    {
        InboxNotification::where('user_id', $r->user()->id)->where(fn ($w) => $w->whereNull('link')->orWhere('link', 'not like', 'b:%'))->whereNull('read_at')->when($r->input('id'), fn ($q, $id) => $q->whereKey($id))->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    private function me(User $u, DeliveryCompany $c): array
    {
        $m = Membership::where(['user_id' => $u->id, 'scope' => 'tenant', 'scope_id' => $c->id])->with('role')->first();

        return [
            'id' => $u->public_id, 'name' => $u->name, 'email' => $u->email, 'role' => $m?->role?->name, 'role_key' => $m?->role?->key,
            'permissions' => Rbac::permissionsOf($u, 'tenant', $c->id),
            'company' => ['id' => $c->public_id, 'name' => $c->trade_name, 'city' => $c->city, 'status' => $c->status],
            'companies' => $this->memberships($u)->map(fn ($x) => ['id' => $x[1]->public_id, 'name' => $x[1]->trade_name])->values(),
        ];
    }
}
