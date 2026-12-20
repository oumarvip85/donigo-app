<?php

namespace App\Support;

use App\Domain\Marketplace;
use App\Jobs\SendOfferPushes;
use App\Models\DeliveryRequest;
use App\Models\DeviceToken;
use App\Models\PushAttempt;
use App\Models\RequestOffer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * D52 — push des offres aux livreurs, application fermée comprise : message FCM « notification + données » (affiché par Android
 * sans code Dart), un essai par installation journalisé dans push_attempts. « fcm_accepted » signifie accepté par FCM, jamais « reçu ».
 * Hébergement mutualisé sans processus permanent : envoi après la réponse HTTP, reprises par la tâche planifiée chaque minute.
 */
class OfferPush
{
    public const OPEN = ['queued', 'retry_wait'];

    private const MAX_RETRIES = 5;

    private const STUCK_SECONDS = 120;

    /** Prépare un envoi par téléphone du livreur (idempotent) ; envoi effectif après la réponse. */
    public static function enqueue(RequestOffer $o, int $ringSeq = 0): int
    {
        $userId = $o->courier?->user_id;
        if (! $userId) {
            return 0;
        }
        $n = 0;
        foreach (DeviceToken::where('user_id', $userId)->where('app', 'courier')->get() as $t) {
            $a = PushAttempt::firstOrCreate(['request_offer_id' => $o->id, 'device_token_id' => $t->id, 'ring_seq' => $ringSeq],
                ['user_id' => $userId, 'kind' => 'offer', 'status' => 'queued', 'next_attempt_at' => now(), 'expires_at' => $o->expires_at]);
            $n += $a->wasRecentlyCreated ? 1 : 0;
        }
        if ($n > 0) {
            self::kick();
        }

        return $n;
    }

    /** Un seul traitement différé par requête HTTP ou tâche planifiée. */
    public static function kick(): void
    {
        static $planned = false;
        if ($planned && ! app()->runningUnitTests()) {
            return;
        }
        $planned = true;
        SendOfferPushes::dispatchAfterResponse();
    }

    /**
     * Traite les envois dus : expiration, reprise des envois bloqués, puis envoi. $wait : secondes pendant lesquelles on attend
     * les reprises proches (après la réponse HTTP uniquement), bornées par la validité des offres.
     */
    public static function drain(int $wait = 0, int $limit = 100): array
    {
        $stats = ['sent' => 0, 'accepted' => 0, 'retry' => 0, 'failed' => 0, 'expired' => 0];
        $until = microtime(true) + $wait;
        do {
            $stats['expired'] += self::expire();
            PushAttempt::where('status', 'sending')->where('send_started_at', '<', now()->subSeconds(self::STUCK_SECONDS))
                ->update(['status' => 'retry_wait', 'next_attempt_at' => now(), 'error_code' => 'stuck_sending']);
            $due = PushAttempt::whereIn('status', self::OPEN)->where(fn ($w) => $w->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                ->orderBy('id')->limit($limit)->get();
            foreach ($due as $a) {
                // réservation atomique : deux traitements simultanés n'envoient jamais deux fois le même essai
                if (PushAttempt::where('id', $a->id)->where('status', $a->status)->update(['status' => 'sending', 'send_started_at' => now()]) !== 1) {
                    continue;
                }
                $res = self::sendOne($a->fresh());
                $stats['sent']++;
                $stats[$res]++;
            }
            $next = PushAttempt::where('status', 'retry_wait')->min('next_attempt_at');
            $sleep = $next ? max(0, Carbon::parse($next)->getTimestamp() - time()) : null;
            if ($sleep === null || microtime(true) + $sleep > $until) {
                break;
            }
            usleep(max(200000, $sleep * 1000000));
        } while (true);

        return $stats;
    }

    /** Essais devenus sans objet : offre échue, prise, refusée ou retirée. */
    private static function expire(): int
    {
        $n = PushAttempt::whereIn('status', self::OPEN)->whereNotNull('expires_at')->where('expires_at', '<=', now())->update(['status' => 'expired']);

        return $n + PushAttempt::whereIn('status', self::OPEN)->where('kind', 'offer')
            ->whereHas('offer', fn ($w) => $w->whereNotIn('status', Marketplace::OPEN_OFFER))->update(['status' => 'expired', 'error_code' => 'offer_closed']);
    }

    /** Envoie un essai réservé (statut « sending ») et en enregistre l'issue : accepted | retry | failed | expired. */
    public static function sendOne(PushAttempt $a): string
    {
        $t = $a->token;
        if (! $t) {
            return self::fail($a, 'token_removed');
        }
        if (! Push::enabled()) {
            return self::fail($a, 'push_not_configured');
        }
        $msg = $a->kind === 'test' ? self::testMessage($a, $t) : self::offerMessage($a, $t);
        if ($msg === null) {
            $a->update(['status' => 'expired', 'error_code' => 'offer_closed']);

            return 'expired';
        }
        [$project, $access] = Push::credentials();
        if (! $access) {
            return self::retry($a, 'auth_unavailable', null, null);
        }
        try {
            $r = Http::withToken($access)->timeout(8)->post("https://fcm.googleapis.com/v1/projects/$project/messages:send", ['message' => $msg]);
        } catch (\Throwable $e) {
            return self::retry($a, 'network_error', null, null);
        }
        if ($r->successful()) {
            $a->update(['status' => 'fcm_accepted', 'fcm_message_id' => mb_substr((string) $r->json('name'), 0, 200), 'fcm_accepted_at' => now(), 'http_status' => $r->status(), 'error_code' => null]);

            return 'accepted';
        }
        $code = self::errorCode($r->json() ?? []) ?? 'HTTP_'.$r->status();
        $status = $r->status();
        if (in_array($code, ['UNREGISTERED', 'NOT_FOUND'], true) || $status === 404) {
            // installation désinstallée ou jeton périmé : on retire le jeton, la session du livreur reste valide
            $a->update(['device_token_id' => null]);
            $t->delete();
            Log::info('push.token_unregistered', ['attempt' => $a->id]);

            return self::fail($a, $code, $status);
        }
        if ($code === 'SENDER_ID_MISMATCH') {
            Log::critical('push.sender_id_mismatch', ['attempt' => $a->id, 'project' => $project]);
            Platform::emit('push.sender_id_mismatch', 'push_attempt', $a->id);

            return self::fail($a, $code, $status);
        }
        if ($code === 'INVALID_ARGUMENT') {
            // d'abord une erreur de message (jamais le jeton supprimé à l'aveugle)
            Log::error('push.invalid_argument', ['attempt' => $a->id, 'detail' => mb_substr((string) $r->json('error.message'), 0, 300), 'keys' => array_keys($msg)]);

            return self::fail($a, $code, $status);
        }
        if ($status === 401) {
            Cache::forget('push:access');

            return self::retry($a, $code, $status, null);
        }
        if ($status === 429 || $status >= 500 || in_array($code, ['QUOTA_EXCEEDED', 'UNAVAILABLE', 'INTERNAL'], true)) {
            return self::retry($a, $code, $status, $r->header('Retry-After'));
        }

        return self::fail($a, $code, $status);
    }

    private static function errorCode(array $j): ?string
    {
        foreach ((array) ($j['error']['details'] ?? []) as $d) {
            if (! empty($d['errorCode'])) {
                return (string) $d['errorCode'];
            }
        }

        return $j['error']['status'] ?? null;
    }

    private static function fail(PushAttempt $a, string $code, ?int $http = null): string
    {
        $a->update(['status' => 'failed_permanent', 'error_code' => mb_substr($code, 0, 60), 'http_status' => $http]);

        return 'failed';
    }

    /** Reprise bornée : délai exponentiel (2, 4, 8, 16 s…) + aléa, Retry-After respecté, jamais au-delà de la validité de l'offre. */
    private static function retry(PushAttempt $a, string $code, ?int $http, $retryAfter): string
    {
        $n = $a->retry_count + 1;
        if ($n > self::MAX_RETRIES) {
            return self::fail($a, $code, $http);
        }
        $delay = min(30, 2 ** $n) + random_int(0, 1000) / 1000;
        if (is_numeric($retryAfter)) {
            $delay = max($delay, min(300, (int) $retryAfter));
        }
        $at = now()->addMilliseconds((int) ($delay * 1000));
        if ($a->expires_at && $at->gte($a->expires_at)) {
            $a->update(['status' => 'expired', 'retry_count' => $n, 'error_code' => mb_substr($code, 0, 60), 'http_status' => $http]);

            return 'expired';
        }
        $a->update(['status' => 'retry_wait', 'retry_count' => $n, 'next_attempt_at' => $at, 'error_code' => mb_substr($code, 0, 60), 'http_status' => $http]);

        return 'retry';
    }

    /**
     * Notification visible (affichée par Android même application fermée) + données pour ouvrir l'offre.
     * Priorité haute, durée de vie = validité restante, une notification par offre (tag), contenu masqué sur l'écran verrouillé.
     */
    public static function offerMessage(PushAttempt $a, DeviceToken $t): ?array
    {
        $o = $a->offer()->with('request')->first();
        if (! $o || ! in_array($o->status, Marketplace::OPEN_OFFER, true) || ! $o->expires_at || $o->expires_at->lte(now()->addSecond())) {
            return null;
        }
        $q = $o->request;
        $ttl = max(1, (int) now()->diffInSeconds($o->expires_at, true));
        $title = $q->mode === 'scheduled' ? 'Réservation de livraison proposée' : 'Nouvelle demande de livraison';
        [$route, $total] = Marketplace::offerSummary($q);
        if ($q->station) { // expédition vers l'intérieur : le livreur sait avant d'accepter qu'il dépose le colis en gare
            $title = 'Expédition du colis en gare'.($q->mode === 'scheduled' ? ' (réservation)' : '');
        }
        if ($q->group_id) { // envoi groupé : « Envoi groupé : 3 livraisons »
            $title = 'Envoi groupé : '.DeliveryRequest::where('group_id', $q->group_id)->where('status', 'searching')->count().' livraisons';
        }
        $body = $route.' · '.number_format($total, 0, ',', ' ').' F CFA'
            .($o->match_basis === 'zone' ? ' · dans votre zone' : '');

        $data = ['type' => 'delivery_offer', 'offer_id' => (string) $o->public_id, 'reference' => (string) $q->reference, 'expires_at' => $o->expires_at->toIso8601String(),
            'match_basis' => (string) ($o->match_basis ?? ''), 'title' => $title, 'body' => $body, 'attempt' => (string) $a->id, 'ring_seq' => (string) $a->ring_seq];
        if ($t->ring === 'native') {
            // application avec sonnerie native : message « données » seul, l'application affiche la notification et joue elle-même
            // la sonnerie DoniGo (indépendante du son du canal, réglable ou bridé selon les téléphones), puis accuse réception.
            return ['token' => $t->token, 'data' => $data + self::ackData($a),
                'android' => ['priority' => 'HIGH', 'ttl' => $ttl.'s', 'collapse_key' => 'offer_'.$o->public_id]];
        }

        return ['token' => $t->token,
            'notification' => ['title' => $title, 'body' => $body],
            'data' => ['type' => 'delivery_offer', 'offer_id' => (string) $o->public_id, 'reference' => (string) $q->reference, 'expires_at' => $o->expires_at->toIso8601String(),
                'match_basis' => (string) ($o->match_basis ?? ''), 'title' => $title, 'body' => $body, 'attempt' => (string) $a->id],
            'android' => ['priority' => 'HIGH', 'ttl' => $ttl.'s', 'collapse_key' => 'offer_'.$o->public_id,
                'notification' => ['channel_id' => 'donigo_appel', 'sound' => 'donigo_sonnerie', 'tag' => 'offer_'.$o->public_id, 'visibility' => 'PRIVATE',
                    'notification_priority' => 'PRIORITY_MAX', 'default_vibrate_timings' => true, 'color' => '#4A1640']]];
    }

    private static function testMessage(PushAttempt $a, DeviceToken $t): ?array
    {
        if ($a->expires_at && $a->expires_at->lte(now())) {
            return null;
        }

        if ($t->ring === 'native') {
            return ['token' => $t->token, 'data' => ['type' => 'push_test', 'attempt' => (string) $a->id, 'title' => 'Test de sonnerie DoniGo',
                'body' => 'Si votre téléphone sonne, les demandes vous parviendront application fermée.', 'expires_at' => now()->addSeconds(20)->toIso8601String()] + self::ackData($a),
                'android' => ['priority' => 'HIGH', 'ttl' => '300s']];
        }

        return ['token' => $t->token,
            'notification' => ['title' => 'Test de réception DoniGo', 'body' => 'Si vous voyez ce message, les demandes vous parviendront application fermée.'],
            'data' => ['type' => 'push_test', 'attempt' => (string) $a->id],
            'android' => ['priority' => 'HIGH', 'ttl' => '300s', 'notification' => ['channel_id' => 'donigo_appel', 'sound' => 'donigo_sonnerie', 'tag' => 'push_test', 'visibility' => 'PRIVATE']]];
    }

    /** Accusé de réception signé : le téléphone le renvoie sans session (application fermée), jamais réutilisable pour un autre envoi. */
    public static function ackKey(int $attemptId): string
    {
        return substr(hash_hmac('sha256', 'push-ack:'.$attemptId, (string) config('app.key')), 0, 32);
    }

    private static function ackData(PushAttempt $a): array
    {
        return ['ack' => self::ackKey($a->id), 'ack_url' => url('/api/v1/push/ack')];
    }

    /** Accusé du téléphone : reçu, puis sonné (ou raison du silence : mode silencieux, autorisation, canal…). */
    public static function ack(int $attemptId, string $key, string $state): bool
    {
        if (! hash_equals(self::ackKey($attemptId), $key)) {
            return false;
        }
        $a = PushAttempt::find($attemptId);
        if (! $a) {
            return false;
        }
        $rang = str_starts_with($state, 'rang');
        $a->update(['received_at' => $a->received_at ?? now(), 'rang_at' => $rang ? ($a->rang_at ?? now()) : $a->rang_at, 'ring_state' => mb_substr($state, 0, 160)]);
        if ($a->token && preg_match('/\b(ringer=\S+ vol=\S+ perm=\S+ ch=\S+)/', $state, $m)) {
            $a->token->update(['channel_state' => mb_substr($m[1], 0, 160)]);
        }

        return true;
    }

    /** Push de test du livreur vers ses propres téléphones (envoi immédiat, résultat FCM renvoyé). */
    public static function test(int $userId): array
    {
        $out = [];
        foreach (DeviceToken::where('user_id', $userId)->where('app', 'courier')->get() as $t) {
            $a = PushAttempt::create(['user_id' => $userId, 'device_token_id' => $t->id, 'kind' => 'test', 'status' => 'sending', 'send_started_at' => now(), 'expires_at' => now()->addMinutes(5)]);
            self::sendOne($a);
            $a->refresh();
            $out[] = ['status' => $a->status, 'error_code' => $a->error_code, 'app_version' => $t->app_version, 'attempt' => $a->id];
        }

        return $out;
    }

    /** Ouverture de la notification signalée par l'application (indicatif). */
    /**
     * Élargissement du cercle : nouvelle sonnerie pour les livreurs déjà sollicités qui n'ont ni répondu ni ouvert la demande,
     * juste avant la fin de leur sonnerie précédente (sonnerie du téléphone limitée à $ringLen secondes). Téléphones à sonnerie native seulement.
     */
    public static function reRing(RequestOffer $o, int $seq, int $ringLen, int $step): int
    {
        if ($o->status !== 'sent' || PushAttempt::where('request_offer_id', $o->id)->whereNotNull('opened_at')->exists()) {
            return 0;
        }
        $lastAt = PushAttempt::where('request_offer_id', $o->id)->max('created_at');
        if ($lastAt && now()->diffInSeconds(\Illuminate\Support\Carbon::parse($lastAt), true) < max(0, $ringLen - $step)) {
            return 0; // la sonnerie précédente dure encore au-delà de la prochaine étape
        }
        $userId = $o->courier?->user_id;
        if (! $userId || ! DeviceToken::where('user_id', $userId)->where('app', 'courier')->where('ring', 'native')->exists()) {
            return 0;
        }
        $n = 0;
        foreach (DeviceToken::where('user_id', $userId)->where('app', 'courier')->where('ring', 'native')->get() as $t) {
            $a = PushAttempt::firstOrCreate(['request_offer_id' => $o->id, 'device_token_id' => $t->id, 'ring_seq' => $seq],
                ['user_id' => $userId, 'kind' => 'offer', 'status' => 'queued', 'next_attempt_at' => now(), 'expires_at' => $o->expires_at]);
            $n += $a->wasRecentlyCreated ? 1 : 0;
        }
        $n > 0 && self::kick();

        return $n;
    }

    public static function opened(int $userId, string $offerPublicId): void
    {
        $o = RequestOffer::where('public_id', $offerPublicId)->first();
        if ($o) {
            PushAttempt::where('user_id', $userId)->where('request_offer_id', $o->id)->whereNull('opened_at')->update(['opened_at' => now()]);
        }
    }
}
