<?php

namespace App\Support;

use App\Models\IntegrationConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Firebase Realtime Database, utilisée uniquement comme canal de diffusion du suivi en direct.
 * Le serveur DoniGo est le seul écrivain (compte de service du projet des notifications) ;
 * les applications lisent un nœud de mission grâce à un jeton personnalisé émis après contrôle de session,
 * et seulement si le serveur les a inscrites dans tracking_acl (règles installées par tracking:rtdb-setup).
 * Toute panne Firebase est non bloquante : les applications retombent sur l'instantané HTTPS.
 */
class Rtdb
{
    public const RULES = ['rules' => [
        '.read' => false, '.write' => false,
        'tracking' => ['$key' => ['.read' => "auth != null && root.child('tracking_acl').child(\$key).child(auth.uid).val() === true"]],
    ]];

    /** Compte de service Firebase (même intégration que les notifications). */
    private static function account(): ?array
    {
        $i = IntegrationConfig::where('key', 'push')->first();
        $sa = json_decode($i?->secrets()['service_account'] ?? '', true);
        if (! is_array($sa) || empty($sa['private_key']) || empty($sa['client_email'])) {
            return null;
        }
        $sa['project_id'] = $i->public_config['project_id'] ?? $sa['project_id'] ?? null;
        $sa['database_url'] = $i->public_config['database_url'] ?? null;

        return $sa;
    }

    private static function b64(string $x): string
    {
        return rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
    }

    private static function access(array $sa): ?string
    {
        return Cache::get('rtdb:access') ?? (function () use ($sa) {
            $now = time();
            $u = self::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.self::b64(json_encode(['iss' => $sa['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.database https://www.googleapis.com/auth/userinfo.email', 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600]));
            if (! openssl_sign($u, $sig, $sa['private_key'], 'sha256WithRSAEncryption')) {
                return null;
            }
            $tok = Http::asForm()->timeout(8)->post('https://oauth2.googleapis.com/token', ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $u.'.'.self::b64($sig)])->json('access_token');
            if ($tok) {
                Cache::put('rtdb:access', $tok, now()->addMinutes(50));
            }

            return $tok;
        })();
    }

    /** Adresse de la base : configurée, sinon détectée parmi les adresses par défaut du projet (résultat mémorisé). */
    public static function url(bool $refresh = false): ?string
    {
        $sa = self::account();
        if (! $sa) {
            return null;
        }
        if ($sa['database_url']) {
            return rtrim($sa['database_url'], '/');
        }
        if (! $refresh && ($c = Cache::get('rtdb:url')) !== null) {
            return $c ?: null;
        }
        $p = $sa['project_id'];
        $tok = $p ? self::access($sa) : null;
        $found = '';
        foreach ($tok ? ["https://{$p}-default-rtdb.europe-west1.firebasedatabase.app", "https://{$p}-default-rtdb.firebaseio.com", "https://{$p}-default-rtdb.asia-southeast1.firebasedatabase.app"] : [] as $u) {
            try {
                if (Http::timeout(6)->withToken($tok)->get($u.'/.json', ['shallow' => 'true'])->ok()) {
                    $found = $u;
                    break;
                }
            } catch (\Throwable) {
            }
        }
        $found ? Cache::forever('rtdb:url', $found) : Cache::put('rtdb:url', '', now()->addMinutes(10));

        return $found ?: null;
    }

    public static function available(): bool
    {
        return self::url() !== null;
    }

    /** Écriture serveur (PUT, PATCH ou DELETE). Échec journalisé sans coordonnées, jamais bloquant. */
    public static function write(string $method, string $path, array|bool|null $data = null): bool
    {
        $sa = self::account();
        $url = $sa ? self::url() : null;
        $tok = $url ? self::access($sa) : null;
        if (! $tok) {
            return false;
        }
        if ($method === 'PUT' && $data === null) {
            $method = 'DELETE'; // Firebase : écrire null = supprimer (un corps vide est refusé)
        }
        try {
            $req = Http::timeout(4)->withToken($tok);
            $r = match ($method) {
                'PUT' => $req->put("$url/$path.json", $data),
                'PATCH' => $req->patch("$url/$path.json", $data),
                default => $req->delete("$url/$path.json"),
            };
            if ($r->status() === 401) {
                Cache::forget('rtdb:access');
            }
            if (! $r->successful()) {
                Log::warning('rtdb.write_failed', ['status' => $r->status(), 'path' => explode('/', $path)[0]]);
            }

            return $r->successful();
        } catch (\Throwable $e) {
            Log::warning('rtdb.write_error', ['error' => class_basename($e)]);

            return false;
        }
    }

    /** Jeton personnalisé Firebase (1 h) pour l'identifiant donné ; aucune donnée personnelle dans les revendications. */
    public static function customToken(string $uid): ?string
    {
        $sa = self::account();
        if (! $sa) {
            return null;
        }
        $now = time();
        $u = self::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.self::b64(json_encode(['iss' => $sa['client_email'], 'sub' => $sa['client_email'],
            'aud' => 'https://identitytoolkit.googleapis.com/google.identity.identitytoolkit.v1.IdentityToolkit', 'iat' => $now, 'exp' => $now + 3600, 'uid' => $uid]));

        return openssl_sign($u, $sig, $sa['private_key'], 'sha256WithRSAEncryption') ? $u.'.'.self::b64($sig) : null;
    }

    public static function installRules(): bool
    {
        return self::write('PUT', '.settings/rules', self::RULES);
    }
}
