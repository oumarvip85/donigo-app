<?php

namespace App\Support;

use App\Models\IntegrationConfig;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Envoi de SMS via l'intégration « sms » (adaptateur Orange SMS API Côte d'Ivoire).
 * Jeton OAuth2 mis en cache (~55 min), renouvelé sur 401. Journal sms_messages : numéro masqué, jamais le texte.
 */
class Sms
{
    public const ORANGE = 'https://api.orange.com';

    /** Expéditeur technique Orange CI (numéro court du contrat). */
    public const ORANGE_SENDER = 'tel:+2250000';

    /** @return array{0: bool, 1: string} [ok, identifiant fournisseur ou message d'erreur] */
    public static function send(string $phone, string $text, string $purpose, bool $requireActive = true): array
    {
        $i = IntegrationConfig::where('key', 'sms')->first();
        $to = self::ivorian($phone);
        if (! $i || ($requireActive && $i->status !== 'active')) {
            return self::log($to ?? $phone, $purpose, $i?->provider, false, 'Service SMS inactif');
        }
        if (! $to) {
            return self::log($phone, $purpose, $i->provider, false, 'Numéro ivoirien attendu (+225 et 10 chiffres)');
        }
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 480) {
            return self::log($to, $purpose, $i->provider, false, 'Texte vide ou trop long');
        }
        try {
            [$ok, $res] = match ($i->provider) {
                'orange' => self::orangeSend($i, $to, $text),
                default => [false, 'Adaptateur '.$i->provider.' non intégré'],
            };
        } catch (\Throwable $e) {
            [$ok, $res] = [false, 'Échec de connexion : '.mb_substr($e->getMessage(), 0, 120)];
        }

        return self::log($to, $purpose, $i->provider, $ok, $res);
    }

    /** +225 suivi de 10 chiffres, sinon null. */
    public static function ivorian(?string $p): ?string
    {
        $p = preg_replace('/[\s.\-()]/', '', (string) $p);
        if (preg_match('/^(?:\+|00)?225(\d{10})$/', $p, $m) || preg_match('/^(0\d{9})$/', $p, $m)) {
            return '+225'.$m[1];
        }

        return null;
    }

    /** Jeton secret de l'URL des accusés de réception (dérivé de la clé de l'application, jamais stocké). */
    public static function drToken(): string
    {
        return substr(hash_hmac('sha256', 'orange-sms-dr', (string) config('app.key')), 0, 40);
    }

    public static function drUrl(): string
    {
        return url('/api/v1/webhooks/orange/sms-dr/'.self::drToken());
    }

    public static function mask(string $p): string
    {
        return mb_strlen($p) > 8 ? mb_substr($p, 0, 6).str_repeat('•', mb_strlen($p) - 8).mb_substr($p, -2) : '••••';
    }

    /** Test de connexion Orange : jeton + solde du forfait (aucun SMS consommé). */
    public static function orangeBalance(IntegrationConfig $i): array
    {
        $r = self::orange($i, fn ($t) => Http::withToken($t)->acceptJson()->timeout(15)->get(self::ORANGE.'/sms/admin/v1/contracts', ['country' => 'CIV']));
        if (! $r->ok()) {
            return [false, 'Orange : '.self::error($r)];
        }
        $rows = collect(array_is_list((array) $r->json()) ? $r->json() : [$r->json()])->filter(fn ($c) => is_array($c) && isset($c['availableUnits']));
        if ($rows->isEmpty()) {
            return [false, 'Orange : authentification réussie mais aucun forfait SMS sur le compte'];
        }
        $active = $rows->filter(fn ($c) => strtoupper((string) ($c['status'] ?? 'ACTIVE')) === 'ACTIVE' && (int) $c['availableUnits'] > 0);
        $units = (int) $active->sum('availableUnits');
        $exp = $active->pluck('expirationDate')->filter()->sort()->first();
        $expTxt = $exp ? ', expiration '.date('d/m/Y', strtotime($exp)) : '';
        if ($units <= 0) {
            return [false, 'Orange : authentification réussie mais 0 SMS disponible (forfait épuisé ou expiré)'];
        }

        return [true, 'Orange SMS : '.number_format($units, 0, ',', ' ').' SMS disponibles'.$expTxt];
    }

    private static function orangeSend(IntegrationConfig $i, string $to, string $text): array
    {
        $req = ['address' => 'tel:'.$to, 'senderAddress' => self::ORANGE_SENDER, 'outboundSMSTextMessage' => ['message' => $text]];
        // nom d'expéditeur uniquement s'il est renseigné (validé par Orange) ; sinon nom par défaut du compte
        if ($name = trim((string) ($i->public_config['sender'] ?? ''))) {
            $req['senderName'] = $name;
        }
        $url = self::ORANGE.'/smsmessaging/v1/outbound/'.rawurlencode(self::ORANGE_SENDER).'/requests';
        $r = self::orange($i, fn ($t) => Http::withToken($t)->acceptJson()->timeout(20)->post($url, ['outboundSMSMessageRequest' => $req]));
        if ($r->status() !== 201 && ! $r->ok()) {
            return [false, 'Orange : '.self::error($r)];
        }
        $res = (string) ($r->json('outboundSMSMessageRequest.resourceURL') ?? '');

        return [true, $res !== '' ? basename(parse_url($res, PHP_URL_PATH) ?: $res) : 'envoyé'];
    }

    /** Exécute une requête avec le jeton en cache ; sur 401, renouvelle une fois. */
    private static function orange(IntegrationConfig $i, callable $call): Response
    {
        $id = (string) ($i->public_config['account'] ?? '');
        $secret = (string) ($i->secrets()['api_key'] ?? '');
        if ($id === '' || $secret === '') {
            throw new \RuntimeException('Client ID et Client secret Orange requis');
        }
        $key = 'sms.orange.token.'.hash('sha256', $id.'|'.$secret);
        for ($try = 0; $try < 2; $try++) {
            $token = Cache::get($key);
            if (! $token) {
                $t = Http::withBasicAuth($id, $secret)->asForm()->acceptJson()->timeout(15)->post(self::ORANGE.'/oauth/v3/token', ['grant_type' => 'client_credentials']);
                if (! $t->ok() || ! ($token = $t->json('access_token'))) {
                    throw new \RuntimeException('authentification refusée ('.self::error($t).')');
                }
                Cache::put($key, $token, max(60, (int) ($t->json('expires_in') ?? 3600) - 300));
            }
            $r = $call($token);
            if ($r->status() !== 401) {
                return $r;
            }
            Cache::forget($key);
        }

        return $r;
    }

    private static function error(Response $r): string
    {
        $j = (array) $r->json();
        $svc = $j['requestError']['serviceException'] ?? $j['requestError']['policyException'] ?? null;
        $txt = $svc ? trim(($svc['messageId'] ?? '').' '.($svc['text'] ?? '').' '.json_encode($svc['variables'] ?? '')) : trim(($j['message'] ?? $j['error'] ?? '').' '.($j['description'] ?? $j['error_description'] ?? ''));

        return 'HTTP '.$r->status().($txt !== '' ? ' — '.mb_substr($txt, 0, 140) : '');
    }

    private static function log(string $to, string $purpose, ?string $provider, bool $ok, string $res): array
    {
        DB::table('sms_messages')->insert(['purpose' => mb_substr($purpose, 0, 40), 'to_masked' => self::mask($to), 'provider' => $provider, 'status' => $ok ? 'sent' : 'failed',
            'provider_id' => $ok ? mb_substr($res, 0, 120) : null, 'error' => $ok ? null : mb_substr($res, 0, 250), 'created_at' => now(), 'updated_at' => now()]);

        return [$ok, $res];
    }
}
