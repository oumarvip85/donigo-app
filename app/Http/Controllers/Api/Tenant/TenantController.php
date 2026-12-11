<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\CustomerProfile;
use App\Models\MerchantOrganization;
use App\Models\Shipment;
use App\Support\DomainError;
use App\Support\Platform;
use App\Support\Rbac;
use App\Support\Tenant;
use Illuminate\Http\Request;

/** Base des contrôleurs D : toutes les requêtes sont filtrées par le tenant de session. */
abstract class TenantController extends Controller
{
    public const STATUS_LABELS = [
        'DRAFT' => 'Brouillon', 'QUOTED' => 'Devis', 'AWAITING_PAYMENT' => 'En attente de paiement', 'CONFIRMED' => 'Recherche livreur', 'SEARCHING' => 'Recherche livreur',
        'ASSIGNED' => 'Assigné', 'EN_ROUTE_PICKUP' => 'En route vers la collecte', 'ARRIVED_PICKUP' => 'Arrivé à la collecte', 'COLLECTED' => 'Collecté',
        'EN_ROUTE_DROPOFF' => 'En livraison', 'ARRIVED_DROPOFF' => 'Arrivé à destination', 'DELIVERED' => 'Livré', 'FAILED_ATTEMPT' => 'Tentative échouée',
        'RESCHEDULED' => 'Relivraison programmée', 'RETURN_PENDING' => 'Retour à effectuer', 'RETURNING' => 'Retour en cours', 'RETURNED' => 'Retourné', 'CANCELLED' => 'Annulé',
    ];

    protected function cid(Request $r): int
    {
        return Tenant::id($r);
    }

    protected function can(Request $r, string $perm): bool
    {
        return in_array($perm, Rbac::permissionsOf($r->user(), 'tenant', $this->cid($r)), true);
    }

    protected function requirePerm(Request $r, string $perm): void
    {
        if (! $this->can($r, $perm)) {
            throw DomainError::forbidden('forbidden', 'Accès refusé : permission « '.$perm.' » requise.');
        }
    }

    protected function shipment(Request $r, string $id): Shipment
    {
        return Shipment::where('company_id', $this->cid($r))->where(fn ($q) => $q->where('public_id', $id)->orWhere('reference', $id))->firstOrFail();
    }

    protected function meta($p): array
    {
        return ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()];
    }

    protected function csv(Request $r, string $name, array $head, iterable $rows, string $action)
    {
        $this->requirePerm($r, 'exports.create');
        Tenant::audit($r, $action, 'export', null, after: array_diff_key($r->query(), ['format' => 1]));

        return Platform::csv($name, $head, $rows);
    }

    /** Libellé minimal de l'expéditeur (aucune donnée d'un autre tenant). */
    protected function ownerLabel(Shipment $s): string
    {
        if ($s->owner_type === 'merchant') {
            return MerchantOrganization::whereKey($s->owner_id)->value('name') ?? 'Commerçant';
        }
        $u = CustomerProfile::with('user:id,name')->find($s->owner_id)?->user;

        return $u?->name ?? 'Particulier';
    }

    protected function shipmentRow(Shipment $s): array
    {
        return [
            'id' => $s->public_id, 'reference' => $s->reference, 'status' => $s->status, 'status_label' => self::STATUS_LABELS[$s->status] ?? $s->status,
            'owner_type' => $s->owner_type, 'sender' => $s->sender_name ?: $this->ownerLabel($s), 'recipient' => $s->recipient_name,
            'courier' => $s->courier?->user?->name, 'courier_id' => $s->courier?->public_id,
            'origin' => $s->origin_commune ?: $s->origin_label, 'destination' => $s->destination_commune ?: $s->destination_label,
            'service' => $s->service, 'zone' => $s->zone, 'price_xof' => (int) $s->price_xof, 'cod_xof' => (int) $s->cod_amount_xof,
            'due_at' => $s->due_at, 'late' => $s->due_at && ! in_array($s->status, ['DELIVERED', 'CANCELLED', 'RETURNED'], true) && $s->due_at->isPast(),
            'incident_open' => (bool) $s->incident_open, 'version' => (int) $s->version, 'created_at' => $s->created_at,
        ];
    }
}
