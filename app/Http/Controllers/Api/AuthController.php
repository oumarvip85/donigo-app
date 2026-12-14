<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeliveryCompany;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\MerchantOrganization;
use App\Models\Role;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Platform;
use App\Support\Rbac;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use PragmaRX\Google2FA\Google2FA;

/**
 * S01 — authentification super administration : mot de passe puis TOTP obligatoire.
 * Les comptes sans membership plateforme (D/B/L/C) sont refusés avec la même réponse générique.
 */
class AuthController extends Controller
{
    private const MAX_FAILS = 5;

    public function csrf(Request $r)
    {
        return response()->json(['ok' => true]);
    }

    public function login(Request $r)
    {
        $data = $r->validate(['email' => 'required|email|max:190', 'password' => 'required|string|max:200']);
        $key = 'login:'.$r->ip();
        if (RateLimiter::tooManyAttempts($key, 20)) {
            return Platform::error('rate_limited', 'Trop de tentatives, réessayez dans quelques minutes.', 429);
        }
        RateLimiter::hit($key, 600);

        $user = User::where('email', mb_strtolower($data['email']))->first();
        $generic = fn () => Platform::error('invalid_credentials', 'Identifiants incorrects ou compte non autorisé.', 422);

        if ($user && $user->locked_until && $user->locked_until->isFuture()) {
            return Platform::error('account_locked', 'Compte temporairement verrouillé après plusieurs échecs. Réessayez plus tard.', 423);
        }
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            if ($user) {
                $user->failed_logins++;
                if ($user->failed_logins >= self::MAX_FAILS) {
                    $user->locked_until = now()->addMinutes(15);
                    $user->failed_logins = 0;
                }
                $user->save();
                Platform::audit($user, 'auth.login_failed', 'user', $user->public_id, outcome: 'failure');
            }

            return $generic();
        }
        if ($user->status !== 'active' || ! $user->platformMembership()) {
            Platform::audit($user, 'auth.login_refused_scope', 'user', $user->public_id, outcome: 'failure');

            return $generic();
        }

        $r->session()->regenerate();
        $r->session()->put('mfa_pending', ['uid' => $user->id, 'at' => now()->timestamp]);

        if (! $user->totp_confirmed_at) {
            $secret = (new Google2FA)->generateSecretKey(32);
            $r->session()->put('mfa_setup_secret', $secret);

            return response()->json(['step' => 'mfa_setup', 'otpauth' => $this->otpauth($user, $secret), 'qr_svg' => $this->qr($this->otpauth($user, $secret)), 'secret' => $secret]);
        }

        return response()->json(['step' => 'mfa']);
    }

    public function verifyMfa(Request $r)
    {
        $data = $r->validate(['code' => 'required|string|max:20']);
        $pending = $r->session()->get('mfa_pending');
        if (! $pending || now()->timestamp - $pending['at'] > 300) {
            $r->session()->forget(['mfa_pending', 'mfa_setup_secret']);

            return Platform::error('mfa_expired', 'Étape de vérification expirée. Reconnectez-vous.', 422);
        }
        $user = User::findOrFail($pending['uid']);
        $attempts = 'mfa:'.$user->id;
        if (RateLimiter::tooManyAttempts($attempts, 5)) {
            return Platform::error('rate_limited', 'Trop de codes erronés. Patientez quelques minutes.', 429);
        }
        $g = new Google2FA;
        $setup = $r->session()->get('mfa_setup_secret');
        $secret = $setup ?: $user->totp_secret;
        $code = preg_replace('/\s+/', '', $data['code']);
        $ok = $secret && preg_match('/^\d{6}$/', $code) && $g->verifyKey($secret, $code, 1);
        $usedRecovery = false;
        if (! $ok && ! $setup && $user->recovery_codes) {
            $codes = $user->recovery_codes;
            foreach ($codes as $i => $h) {
                if (Hash::check(strtoupper($code), $h)) {
                    unset($codes[$i]);
                    $user->recovery_codes = array_values($codes);
                    $ok = $usedRecovery = true;
                    break;
                }
            }
        }
        if (! $ok) {
            RateLimiter::hit($attempts, 300);
            Platform::audit($user, 'auth.mfa_failed', 'user', $user->public_id, outcome: 'failure');

            return Platform::error('invalid_code', 'Code incorrect ou expiré.', 422, ['fields' => ['code' => ['Code incorrect ou expiré.']]]);
        }
        RateLimiter::clear($attempts);
        $recovery = null;
        if ($setup) {
            $recovery = collect(range(1, 8))->map(fn () => strtoupper(Str::random(5).'-'.Str::random(5)))->all();
            $user->totp_secret = $setup;
            $user->totp_confirmed_at = now();
            $user->recovery_codes = array_map(fn ($c) => Hash::make($c), $recovery);
        }
        $user->failed_logins = 0;
        $user->last_login_at = now();
        $user->save();

        $r->session()->forget(['mfa_pending', 'mfa_setup_secret']);
        Auth::guard('web')->login($user);
        $r->session()->regenerate();
        $r->session()->forget(['tenant_id', 'tenant_sv', 'tenant_seen']);
        $r->session()->put(['platform_mfa' => true, 'sv' => $user->session_version]);
        Platform::audit($user, $setup ? 'auth.mfa_enrolled' : ($usedRecovery ? 'auth.login_recovery_code' : 'auth.login'), 'user', $user->public_id);

        return response()->json(['user' => $this->me($user), 'recovery_codes' => $recovery]);
    }

    public function show(Request $r)
    {
        return response()->json(['user' => $this->me($r->user())]);
    }

    public function logout(Request $r)
    {
        Platform::audit($r->user(), 'auth.logout', 'user', $r->user()?->public_id);
        Auth::guard('web')->logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    public function forgot(Request $r)
    {
        $r->validate(['email' => 'required|email']);
        $key = 'forgot:'.$r->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return Platform::error('rate_limited', 'Trop de demandes, réessayez plus tard.', 429);
        }
        RateLimiter::hit($key, 900);
        $user = User::where('email', mb_strtolower($r->email))->first();
        if ($user && ($user->platformMembership() || $user->memberships()->whereIn('scope', ['tenant', 'merchant'])->where('status', 'active')->exists() || ($user->preferences['onboarding'] ?? null) === 'merchant')) {
            Password::broker()->sendResetLink(['email' => $user->email]);
            Platform::audit($user, 'auth.password_reset_requested', 'user', $user->public_id);
        }

        return response()->json(['message' => 'Si un compte autorisé correspond à cette adresse, un lien de réinitialisation a été envoyé.']);
    }

    public function reset(Request $r)
    {
        $r->validate(['token' => 'required', 'email' => 'required|email', 'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->numbers()]]);
        $status = Password::broker()->reset($r->only('email', 'password', 'password_confirmation', 'token'), function (User $user, string $password) {
            $user->password = $password;
            $user->session_version++;
            $user->save();
            $user->tokens()->delete();
            Platform::audit($user, 'auth.password_reset', 'user', $user->public_id);
        });
        if ($status !== Password::PASSWORD_RESET) {
            return Platform::error('invalid_token', 'Lien invalide ou expiré.', 422);
        }

        return response()->json(['message' => 'Mot de passe modifié. Connectez-vous.']);
    }

    /** Première installation : crée le propriétaire si aucun n'existe, avec un jeton de configuration serveur. */
    public function setupOwner(Request $r)
    {
        $token = (string) config('donigo.setup_token');
        if ($token === '' || ! hash_equals($token, (string) $r->header('X-Setup-Token'))) {
            return Platform::error('forbidden', 'Jeton d\'installation invalide.', 403);
        }
        $data = $r->validate(['name' => 'required|string|max:120', 'email' => 'required|email|max:190', 'password' => ['required', PasswordRule::min(12)->mixedCase()->numbers()]]);
        Rbac::sync();
        $owner = Role::where(['scope' => 'platform', 'key' => 'owner'])->firstOrFail();
        if (Membership::where('role_id', $owner->id)->where('status', 'active')->exists()) {
            return Platform::error('already_installed', 'Un propriétaire existe déjà.', 409);
        }
        $user = DB::transaction(function () use ($data, $owner) {
            $u = User::create(['name' => $data['name'], 'email' => mb_strtolower($data['email']), 'password' => $data['password'], 'status' => 'active']);
            Membership::create(['user_id' => $u->id, 'scope' => 'platform', 'role_id' => $owner->id, 'status' => 'active']);

            return $u;
        });
        Platform::audit($user, 'setup.owner_created', 'user', $user->public_id);

        return response()->json(['ok' => true], 201);
    }

    /** Lecture publique d'une invitation (sans divulguer l'adresse complète). */
    public function invitation(string $token)
    {
        $inv = Invitation::where('token_hash', hash('sha256', $token))->with('role')->first();
        if (! $inv || $inv->accepted_at || $inv->revoked_at || $inv->expires_at->isPast()) {
            return Platform::error('invitation_invalid', 'Invitation invalide, expirée ou déjà utilisée.', 410);
        }

        return response()->json(['email' => Platform::mask($inv->email), 'role' => $inv->role->name, 'scope' => $inv->scope, 'expires_at' => $inv->expires_at]);
    }

    public function acceptInvitation(Request $r, string $token)
    {
        $data = $r->validate(['name' => 'required|string|max:120', 'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->numbers()]]);

        return DB::transaction(function () use ($token, $data) {
            $inv = Invitation::where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (! $inv || $inv->accepted_at || $inv->revoked_at || $inv->expires_at->isPast()) {
                throw new DomainError('invitation_invalid', 'Invitation invalide, expirée ou déjà utilisée.', 410);
            }
            if ($inv->scope === 'courier') { // D43 : inscription dans l'application, approbation par la plateforme
                throw new DomainError('invitation_invalid', 'Les livreurs s\'inscrivent dans l\'application Donigo Livreur, puis sont approuvés par la plateforme.', 410);
            }
            if ($inv->scope === 'tenant') {
                $company = DeliveryCompany::findOrFail($inv->scope_id);
                if ($company->status !== 'approved') {
                    throw DomainError::forbidden('company_not_active', 'L\'entreprise n\'est pas active.');
                }
            }
            if ($inv->scope === 'merchant') {
                $org = MerchantOrganization::findOrFail($inv->scope_id);
                if (in_array($org->status, ['rejected', 'suspended'], true)) {
                    throw DomainError::forbidden('merchant_not_active', 'L\'organisation n\'est pas active.');
                }
            }
            $user = User::where('email', $inv->email)->first();
            if (! $user) {
                $user = User::create(['name' => $data['name'], 'email' => $inv->email, 'password' => $data['password'], 'status' => 'active', 'email_verified_at' => now()]);
            }
            Membership::updateOrCreate(
                ['user_id' => $user->id, 'scope' => $inv->scope, 'scope_id' => $inv->scope_id],
                ['role_id' => $inv->role_id, 'status' => 'active', 'granted_by' => $inv->invited_by, 'revoked_at' => null],
            );
            $inv->accepted_at = now();
            $inv->save();
            $cid = $inv->scope === 'tenant' ? $inv->scope_id : null;
            Platform::audit($user, 'invitation.accepted', 'invitation', $inv->public_id, companyId: $cid);
            Platform::emit('membership.created', 'user', $user->public_id, $cid);

            return response()->json(['ok' => true, 'scope' => $inv->scope]);
        });
    }

    private function me(User $u): array
    {
        $m = $u->platformMembership();

        return [
            'id' => $u->public_id,
            'name' => $u->name,
            'email' => $u->email,
            'role' => $m?->role?->name,
            'role_key' => $m?->role?->key,
            // D51 : « catalog.manage » n'existe que pour le super administrateur (non délégable par rôle)
            'permissions' => array_values(array_merge($u->permissionsFor('platform'), $m?->role?->key === 'owner' ? ['catalog.manage'] : [])),
            'recovery_codes_left' => is_array($u->recovery_codes) ? count($u->recovery_codes) : 0,
        ];
    }

    private function otpauth(User $u, string $secret): string
    {
        return (new Google2FA)->getQRCodeUrl(config('donigo.brand_name'), $u->email, $secret);
    }

    private function qr(string $uri): string
    {
        $w = new Writer(new ImageRenderer(new RendererStyle(200, 1), new SvgImageBackEnd));

        return $w->writeString($uri);
    }
}
