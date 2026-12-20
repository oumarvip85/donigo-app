<?php

namespace App\Domain;

use App\Models\CourierProfile;
use App\Models\DeliveryRequest;
use App\Models\Shipment;
use App\Models\User;
use App\Support\AppConfig;
use App\Support\DomainError;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Article payé à la livraison (place de marché) : le livreur encaisse le prix de l'article auprès du destinataire,
 * puis le remet directement au vendeur (espèces ou mobile money) ; le vendeur confirme la réception.
 * Statuts (shipments.cod_status) : expected → collected → handed (remis, déclaré par le livreur) → remitted (reçu, confirmé par le vendeur) ;
 * cancelled si le colis n'est pas livré. Détails dans snapshot.article. Pas de plafond (choix de l'exploitant).
 */
class ArticleCod
{
    public const OPEN = ['collected', 'handed'];

    public static function isMarketplace(Shipment $s): bool
    {
        return (bool) ($s->snapshot['marketplace'] ?? false);
    }

    /** Montant total remis au livreur par le destinataire : article + course si payée à la livraison. */
    public static function totalFor(int $article, ?string $paymentMode, int $price): int
    {
        return $article + ($paymentMode === 'cash_delivery' ? $price : 0);
    }

    public static function forRequest(DeliveryRequest $q): ?array
    {
        $s = $q->shipment;
        if ($s && (int) $s->cod_amount_xof > 0 && self::isMarketplace($s)) {
            return self::view($s);
        }
        $a = (int) $q->article_xof;
        if ($a <= 0) {
            return null;
        }
        $price = (int) ($q->agreed_price_xof ?? $q->proposed_price_xof);

        return ['article_xof' => $a, 'delivery_fee_xof' => $q->payment_mode === 'cash_delivery' ? $price : 0, 'total_xof' => self::totalFor($a, $q->payment_mode, $price),
            'status' => 'expected', 'collected_xof' => null, 'collected_at' => null, 'method' => null, 'handed_at' => null, 'handed_method' => null, 'received_at' => null, 'disputed_at' => null];
    }

    public static function view(Shipment $s): ?array
    {
        $a = (int) $s->cod_amount_xof;
        if ($a <= 0 || ! self::isMarketplace($s)) {
            return null;
        }
        $x = (array) ($s->snapshot['article'] ?? []);
        $mode = $s->snapshot['payment_mode'] ?? null;

        return ['article_xof' => $a, 'delivery_fee_xof' => $mode === 'cash_delivery' ? (int) $s->price_xof : 0, 'total_xof' => self::totalFor($a, $mode, (int) $s->price_xof),
            'status' => $s->cod_status, 'collected_xof' => $x['collected_xof'] ?? null, 'collected_at' => $x['collected_at'] ?? null, 'method' => $x['method'] ?? null,
            'handed_at' => $x['handed_at'] ?? null, 'handed_method' => $x['handed_method'] ?? null, 'received_at' => $x['received_at'] ?? null, 'disputed_at' => $x['disputed_at'] ?? null];
    }

    /** Remise du colis : montant de l'article encaissé (sans écriture comptable plateforme : l'argent va au vendeur). */
    public static function collectPatch(Shipment $s, int $amount, string $method): array
    {
        return ['cod_status' => 'collected', 'snapshot' => ['article' => ['collected_xof' => $amount, 'collected_at' => now()->toIso8601String(), 'method' => $method]] + $s->snapshot];
    }

    /** Colis non remis (annulé, retourné) : plus rien à encaisser. */
    public static function onTransition(Shipment $s, ?string $to): void
    {
        if (in_array($to, ['CANCELLED', 'RETURNED'], true) && $s->cod_status === 'expected' && self::isMarketplace($s)) {
            $s->forceFill(['cod_status' => 'cancelled'])->save();
        }
    }

    private static function patch(Shipment $s, string $status, array $article, string $note, string $actorType, $actorId): Shipment
    {
        $s->forceFill(['cod_status' => $status, 'snapshot' => ['article' => $article + (array) ($s->snapshot['article'] ?? [])] + $s->snapshot])->save();
        ShipmentFlow::event($s, 'article_'.$status, $s->status, $s->status, $actorType, $actorId, $note);

        return $s;
    }

    private static function locked(Shipment $s): Shipment
    {
        return Shipment::lockForUpdate()->find($s->id);
    }

    /** Livreur : somme remise au vendeur. */
    public static function hand(Shipment $s, CourierProfile $c, string $method): Shipment
    {
        return DB::transaction(function () use ($s, $c, $method) {
            $s = self::locked($s);
            if ((int) $s->courier_id !== (int) $c->id || ! self::isMarketplace($s) || $s->cod_status !== 'collected') {
                throw DomainError::rule('article_not_collected', 'Aucune somme d\'article à remettre pour cette course.');
            }
            $amt = (int) ($s->snapshot['article']['collected_xof'] ?? $s->cod_amount_xof);
            $s = self::patch($s, 'handed', ['handed_at' => now()->toIso8601String(), 'handed_method' => $method, 'disputed_at' => null],
                'Somme de l\'article ('.self::fmt($amt).') remise au vendeur'.($method === 'mobile_money' ? ' par mobile money' : ' en espèces'), 'courier', $c->id);
            $req = DeliveryRequest::where('shipment_id', $s->id)->with('sender')->first();
            $req?->sender && Tenant::notifyUser($req->sender, 'shipment', 'Colis '.$s->reference.' : le livreur indique vous avoir remis '.self::fmt($amt), 's:/demandes/'.$req->public_id, 'Confirmez la réception dans le détail de l\'envoi.');

            return $s;
        });
    }

    /** Vendeur : somme reçue (clôture) ou non reçue (la somme redevient à remettre par le livreur). */
    public static function confirm(Shipment $s, User $by, bool $received): Shipment
    {
        return DB::transaction(function () use ($s, $by, $received) {
            $s = self::locked($s);
            if (! self::isMarketplace($s) || ! in_array($s->cod_status, self::OPEN, true)) {
                throw DomainError::rule('article_not_pending', 'Aucune somme d\'article en attente pour cette course.');
            }
            $amt = (int) ($s->snapshot['article']['collected_xof'] ?? $s->cod_amount_xof);
            if ($received) {
                return self::patch($s, 'remitted', ['received_at' => now()->toIso8601String()], 'Somme de l\'article ('.self::fmt($amt).') reçue par le vendeur', 'sender', $by->id);
            }
            if ($s->cod_status !== 'handed') {
                throw DomainError::rule('article_not_handed', 'Le livreur n\'a pas encore indiqué vous avoir remis la somme.');
            }
            $s = self::patch($s, 'collected', ['handed_at' => null, 'handed_method' => null, 'disputed_at' => now()->toIso8601String()], 'Le vendeur indique ne pas avoir reçu la somme de l\'article', 'sender', $by->id);
            $u = CourierProfile::with('user')->find($s->courier_id)?->user;
            $u && Tenant::notifyUser($u, 'incident', 'Colis '.$s->reference.' : le vendeur n\'a pas reçu '.self::fmt($amt), 'l:/articles', 'Contactez le vendeur et remettez-lui la somme de l\'article.');

            return $s;
        });
    }

    /** Sommes d'articles encaissées par le livreur et pas encore confirmées par le vendeur. */
    public static function pending(CourierProfile $c)
    {
        return Shipment::where('courier_id', $c->id)->whereIn('cod_status', self::OPEN)->where('cod_amount_xof', '>', 0)->orderBy('delivered_at')->get()
            ->filter(fn ($s) => self::isMarketplace($s))->values();
    }

    /** Blocage des nouvelles courses : somme encaissée et non remise depuis plus du délai réglé (0 = jamais). */
    public static function overdue(CourierProfile $c): int
    {
        $h = (int) (Marketplace::cfg()['article_remit_hours'] ?? 0);
        if ($h <= 0) {
            return 0;
        }

        return self::pending($c)->filter(fn ($s) => $s->cod_status === 'collected' && $s->delivered_at && $s->delivered_at->lt(now()->subHours($h)))->count();
    }

    public static function enabled($user = false): bool
    {
        return AppConfig::on('article_cod', $user);
    }

    public static function fmt(int $x): string
    {
        return number_format($x, 0, ',', ' ').' F CFA';
    }
}
