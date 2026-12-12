<?php

namespace App\Support;

use App\Models\DeviceToken;
use App\Models\InboxNotification;
use App\Models\IntegrationConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Notifications push FCM (API HTTP v1) : copie des notifications in-app vers les téléphones de l'utilisateur. */
class Push
{
    public const APPS = ['sender', 'courier', 'company'];

    private const SENDER_TYPES = ['request', 'shipment', 'incident', 'claim', 'ticket'];
    private const COURIER_TYPES = ['mission', 'offer', 'courier', 'tour'];

    /** Applications concernées par une notification, d'après son lien (s: expéditeur, l: livreur, /… entreprise) ou son type. */
    public static function appsFor(?string $link, string $type): array
    {
        if ($link === null || $link === '') {
            return array_values(array_filter([
                in_array($type, self::SENDER_TYPES, true) ? 'sender' : null,
                in_array($type, self::COURIER_TYPES, true) || $type === 'broadcast' ? 'courier' : null,
                $type === 'broadcast' ? 'sender' : null,
            ]));
        }
        if (str_starts_with($link, 's:')) {
            return ['sender'];
        }
        if (str_starts_with($link, 'l:')) {
            return ['courier'];
        }
        if (str_starts_with($link, 'b:') || str_starts_with($link, '/admin')) {
            return []; // console commerçant ou plateforme : pas d'application mobile
        }

        return str_starts_with($link, '/') ? ['company'] : [];
    }

    /** Push configuré et actif dans /admin/integrations (mis en cache 60 s pour ne rien coûter sinon). */
    public static function enabled(): bool
    {
        return Cache::remember('push:enabled', 60, fn () => IntegrationConfig::where('key', 'push')->where('provider', 'firebase')->where('status', 'active')->exists());
    }

    /** Appelée à la création d'une notification in-app : envoi différé après la réponse HTTP. */
    public static function queue(InboxNotification $n): void
    {
        if (! self::enabled() || ! self::appsFor($n->link, $n->type)) {
            return;
        }
        if (! DeviceToken::where('user_id', $n->user_id)->whereIn('app', self::appsFor($n->link, $n->type))->exists()) {
            return;
        }
        \App\Jobs\SendPush::dispatchAfterResponse($n->id);
    }

    public static function send(InboxNotification $n): int
    {
        $apps = self::appsFor($n->link, $n->type);
        $tokens = DeviceToken::where('user_id', $n->user_id)->whereIn('app', $apps)->get();
        if ($tokens->isEmpty()) {
            return 0;
        }
        [$project, $access] = self::credentials();
        if (! $access) {
            return 0;
        }
        $sent = 0;
        foreach ($tokens as $t) {
            $r = Http::withToken($access)->timeout(10)->post("https://fcm.googleapis.com/v1/projects/$project/messages:send", ['message' => self::message($n, $t)]);
            if ($r->ok()) {
                $sent++;
                continue;
            }
            $code = $r->json('error.details.0.errorCode') ?? $r->json('error.status');
            if (in_array($code, ['UNREGISTERED', 'INVALID_ARGUMENT', 'NOT_FOUND'], true) || $r->status() === 404) {
                $t->delete(); // application désinstallée ou jeton expiré
            } elseif ($r->status() === 401) {
                Cache::forget('push:access');
            } else {
                Log::warning('push.failed', ['status' => $r->status(), 'code' => $code]);
            }
        }

        return $sent;
    }

    /**
     * Message FCM. Nouvelle demande proposée à un livreur : message « données » prioritaire (kind=call) que l'application
     * transforme en appel entrant (sonnerie en boucle, vibration, plein écran) ; expiré au bout d'une minute.
     */
    public static function message(InboxNotification $n, DeviceToken $t): array
    {
        $title = mb_substr($n->title, 0, 120);
        $body = $n->body ? mb_substr($n->body, 0, 240) : null;
        $data = ['id' => (string) $n->id, 'type' => $n->type, 'link' => (string) ($n->link ?? '')];
        if ($n->type === 'offer' && $t->app === 'courier') {
            return ['token' => $t->token, 'data' => $data + ['kind' => 'call', 'title' => $title, 'body' => (string) $body, 'ttl' => '60'],
                'android' => ['priority' => 'HIGH', 'ttl' => '60s']];
        }

        return ['token' => $t->token, 'notification' => ['title' => $title, 'body' => $body], 'data' => $data,
            'android' => ['priority' => $n->type === 'mission' ? 'HIGH' : 'NORMAL', 'notification' => ['channel_id' => 'donigo', 'color' => '#D10AA4', 'tag' => 'n'.$n->id]]];
    }

    /** [projet, jeton OAuth] à partir du compte de service ; jeton mis en cache 50 min. */
    private static function credentials(): array
    {
        $i = IntegrationConfig::where('key', 'push')->first();
        $sa = json_decode($i?->secrets()['service_account'] ?? '', true);
        if (! is_array($sa) || empty($sa['private_key']) || empty($sa['client_email'])) {
            return [null, null];
        }
        $project = $i->public_config['project_id'] ?? $sa['project_id'] ?? null;
        $access = Cache::get('push:access');
        if (! $access) {
            $b64 = fn ($x) => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
            $now = time();
            $unsigned = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$b64(json_encode(['iss' => $sa['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging', 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600]));
            if (! openssl_sign($unsigned, $sig, $sa['private_key'], 'sha256WithRSAEncryption')) {
                return [$project, null];
            }
            $r = Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/token', ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned.'.'.$b64($sig)]);
            $access = $r->json('access_token');
            if (! $access) {
                Log::warning('push.auth_failed', ['status' => $r->status()]);

                return [$project, null];
            }
            Cache::put('push:access', $access, now()->addMinutes(50));
        }

        return [$project, $access];
    }
}
