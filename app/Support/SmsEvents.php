<?php

namespace App\Support;

use App\Domain\Station;
use App\Jobs\SendEventSms;
use App\Models\DeliveryRequest;
use App\Models\IntegrationConfig;
use App\Models\Shipment;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * SMS automatiques au destinataire (ChapChapSend, templates validés) : code de remise et chaque étape de la course.
 * Un événement n'est actif que si son template est renseigné dans Intégrations › SMS.
 * Un seul envoi par course et par événement (réussi ou non) : jamais de rafale.
 */
class SmsEvents
{
    /** Destinataire uniquement : code + lien à l'acceptation, puis chaque étape. Variables attendues par template. */
    public const EVENTS = [
        'recipient_code' => ['field' => 'tpl_recipient_code', 'on' => 'ASSIGNED', 'label' => 'livreur trouvé + code', 'vars' => ['expediteur', 'code', 'lien']],
        'recipient_link' => ['field' => 'tpl_recipient_link', 'on' => 'ASSIGNED', 'label' => 'livreur trouvé sans code', 'vars' => ['expediteur', 'lien']],
        'recipient_collected' => ['field' => 'tpl_recipient_collected', 'on' => 'COLLECTED', 'label' => 'colis récupéré', 'vars' => ['expediteur', 'lien']],
        'recipient_arrived' => ['field' => 'tpl_recipient_arrived', 'on' => 'ARRIVED_DROPOFF', 'label' => 'livreur arrivé', 'vars' => ['expediteur']],
        'recipient_delivered' => ['field' => 'tpl_recipient_delivered', 'on' => 'DELIVERED', 'label' => 'colis livré', 'vars' => ['expediteur', 'statut', 'heure']],
        'recipient_failed' => ['field' => 'tpl_recipient_failed', 'on' => 'FAILED_ATTEMPT', 'label' => 'livraison reportée', 'vars' => ['expediteur']],
        'recipient_cancelled' => ['field' => 'tpl_recipient_cancelled', 'on' => 'CANCELLED', 'label' => 'envoi annulé', 'vars' => ['expediteur']],
    ];

    private const STATUSES = ['ASSIGNED', 'COLLECTED', 'ARRIVED_DROPOFF', 'DELIVERED', 'FAILED_ATTEMPT', 'CANCELLED'];

    /** Appelé à chaque changement d'état d'un envoi ; l'envoi réel part après la réponse HTTP. */
    public static function onTransition(Shipment $s, ?string $from, ?string $to): void
    {
        if (! ($s->snapshot['marketplace'] ?? false) || ! $to || $to === $from || ! in_array($to, self::STATUSES, true)) {
            return;
        }
        SendEventSms::dispatchAfterResponse($s->id, $to);
    }

    public static function handle(int $shipmentId, string $to): void
    {
        try {
            $i = IntegrationConfig::where('key', 'sms')->first();
            if (! $i || $i->status !== 'active' || $i->provider !== 'chapchapsend') {
                return;
            }
            $s = Shipment::find($shipmentId);
            $q = $s ? DeliveryRequest::where('shipment_id', $s->id)->with('sender')->first() : null;
            if (! $q || ! $q->recipient_phone || ! AppConfig::on('track_link', $q->sender)) {
                return;
            }
            $station = Station::of($s) || $q->station;
            $vars = ['expediteur' => self::short($q->sender?->first_name ?: explode(' ', (string) $q->sender?->name)[0])];
            if ($to === 'ASSIGNED') {
                $code = $q->delivery_code && ! $station ? Crypt::decryptString($q->delivery_code) : null;
                $event = $code ? 'recipient_code' : 'recipient_link';
                if ($code) {
                    $vars['code'] = $code;
                }
            } else {
                $event = collect(self::EVENTS)->search(fn ($e) => $e['on'] === $to);
                // étapes suivantes : seulement si le destinataire a déjà reçu le premier SMS de cette course
                if (! DB::table('sms_messages')->whereIn('purpose', ['recipient_code', 'recipient_link'])->where('ref', $q->reference)->where('status', 'sent')->exists()) {
                    return;
                }
            }
            $tpl = self::template($i, $event);
            if (! $tpl || self::already($event, $q->reference)) {
                return;
            }
            $need = self::EVENTS[$event]['vars'];
            if (in_array('lien', $need, true)) {
                PublicTracking::token($q);
                $vars['lien'] = PublicTracking::url($q);
            }
            if (in_array('statut', $need, true)) {
                $vars['statut'] = $station ? 'déposé à la gare' : 'livré';
            }
            if (in_array('heure', $need, true)) {
                $vars['heure'] = ($s->delivered_at ?? now())->copy()->timezone('Africa/Abidjan')->format('H\hi');
            }
            Sms::send($q->recipient_phone, '', $event, true, ['id' => $tpl, 'vars' => array_intersect_key($vars, array_flip($need))], $q->reference);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function template(IntegrationConfig $i, string $event): ?string
    {
        $id = trim((string) ($i->public_config[self::EVENTS[$event]['field']] ?? ''));

        return $id !== '' ? $id : null;
    }

    private static function already(string $event, ?string $ref): bool
    {
        return $ref !== null && DB::table('sms_messages')->where('purpose', $event)->where('ref', $ref)->exists();
    }

    /** Prénom court et sans caractère hors alphabet SMS courant (évite l'encodage Unicode à 70 caractères). */
    private static function short(?string $v): string
    {
        $v = trim((string) $v);
        $v = strtr($v, ['ê' => 'e', 'â' => 'a', 'ô' => 'o', 'î' => 'i', 'û' => 'u', 'ç' => 'c', 'ë' => 'e', 'ï' => 'i', 'Ê' => 'E', 'Â' => 'A', 'Ô' => 'O', 'Î' => 'I', 'Û' => 'U', '’' => "'"]);
        $v = preg_replace('/[^\p{L}\p{N} \'\-]/u', '', $v) ?? '';

        return mb_substr($v, 0, 15) ?: 'DoniGo';
    }
}
