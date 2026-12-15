<?php

namespace App\Http\Controllers\Api\Platform;

use App\Domain\Station;
use App\Http\Controllers\Controller;
use App\Models\CourierProfile;
use App\Models\CustomerProfile;
use App\Models\DeliveryCompany;
use App\Models\Dispute;
use App\Models\InboxNotification;
use App\Models\MerchantOrganization;
use App\Models\PayoutBatch;
use App\Models\Shipment;
use App\Models\Ticket;
use App\Support\DomainError;
use App\Support\Ledger;
use App\Support\Platform;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** S02 vue générale, S15 livreurs, S16 expéditeurs, S17 livraisons, notifications. */
class NetworkController extends Controller
{
    public const STATUS_LABELS = [
        'DRAFT' => 'Brouillon', 'QUOTED' => 'Devis', 'AWAITING_PAYMENT' => 'En attente de paiement', 'CONFIRMED' => 'Recherche livreur', 'SEARCHING' => 'Recherche livreur',
        'ASSIGNED' => 'Assigné', 'EN_ROUTE_PICKUP' => 'En collecte', 'ARRIVED_PICKUP' => 'En collecte', 'COLLECTED' => 'Collecté', 'EN_ROUTE_DROPOFF' => 'En livraison',
        'ARRIVED_DROPOFF' => 'En livraison', 'DELIVERED' => 'Livré', 'FAILED_ATTEMPT' => 'Tentative échouée', 'RESCHEDULED' => 'Relivraison programmée',
        'RETURN_PENDING' => 'Retour en cours', 'RETURNING' => 'Retour en cours', 'RETURNED' => 'Retourné', 'CANCELLED' => 'Annulé',
    ];

    public function dashboard(Request $r)
    {
        $u = $r->user();
        $days = collect(range(13, 0))->map(fn ($i) => now()->subDays($i)->toDateString());
        $raw = Shipment::where('created_at', '>=', now()->subDays(14)->startOfDay())->select(DB::raw('date(created_at) d'), DB::raw('count(*) n'))->groupBy('d')->pluck('n', 'd');
        $byPartner = Shipment::whereNotNull('company_id')->where('created_at', '>=', now()->subDays(30))->select('company_id', DB::raw('count(*) n'))->groupBy('company_id')->orderByDesc('n')->limit(6)->get();
        $names = DeliveryCompany::whereIn('id', $byPartner->pluck('company_id'))->pluck('trade_name', 'id');
        $fleet = DeliveryCompany::where('status', 'approved')->withCount(['couriers', 'shipments'])->orderByDesc('shipments_count')->limit(8)->get()->map(function ($c) {
            $done = Shipment::where('company_id', $c->id)->whereIn('status', ['DELIVERED', 'FAILED_ATTEMPT', 'RETURNED'])->count();
            $ok = Shipment::where('company_id', $c->id)->where('status', 'DELIVERED')->count();

            return ['id' => $c->public_id, 'name' => $c->trade_name, 'couriers' => $c->couriers_count, 'volume' => $c->shipments_count, 'success_rate' => $done ? round($ok / $done * 100, 1) : null];
        });
        $canFinance = $u->hasPlatformPermission('payouts.read') || $u->hasPlatformPermission('reconciliation.read');

        return response()->json([
            'kpis' => [
                'partners_active' => DeliveryCompany::where('status', 'approved')->count(),
                'couriers' => CourierProfile::where('status', 'approved')->count(),
                'couriers_online' => CourierProfile::where('status', 'approved')->where('available', true)->count(),
                'shipments_30d' => Shipment::where('created_at', '>=', now()->subDays(30))->count(),
                'commissions_xof' => $canFinance ? -1 * Ledger::balance('platform:commission') : null,
            ],
            'activity' => $days->map(fn ($d) => ['date' => $d, 'count' => (int) ($raw[$d] ?? 0)]),
            'by_partner' => $byPartner->map(fn ($x) => ['name' => $names[$x->company_id] ?? '—', 'count' => (int) $x->n]),
            'fleet' => $fleet,
            'alerts' => [
                'approvals' => DeliveryCompany::where('status', 'pending')->count(),
                'disputes' => Dispute::whereIn('status', ['open', 'awaiting_info'])->count(),
                'tickets' => Ticket::where('status', 'open')->count(),
                'payouts' => $canFinance ? PayoutBatch::whereIn('status', ['prepared', 'approved'])->count() : null,
            ],
        ]);
    }

    public function dashboardCsv(Request $r)
    {
        abort_unless($r->user()->hasPlatformPermission('exports.create'), 403);
        Platform::audit($r->user(), 'dashboard.exported', 'dashboard');
        $rows = DeliveryCompany::where('status', 'approved')->withCount(['couriers', 'shipments'])->orderBy('trade_name')->cursor()->map(fn ($c) => [$c->trade_name, $c->city, $c->couriers_count, $c->shipments_count]);

        return Platform::csv('vue-generale.csv', ['Partenaire', 'Ville', 'Livreurs', 'Livraisons'], $rows);
    }

    // ---------------- S15 ----------------
    public function couriers(Request $r)
    {
        $q = CourierProfile::with(['user:id,name', 'company:id,public_id,trade_name'])
            ->when($r->q, fn ($q, $s) => $q->whereHas('user', fn ($w) => $w->where('name', 'like', "%$s%")))
            ->when($r->company, fn ($q, $c) => $q->whereHas('company', fn ($w) => $w->where('public_id', $c)))
            ->when($r->zone, fn ($q, $z) => $q->where('zone', $z))
            ->when($r->vehicle, fn ($q, $v) => $q->where('vehicle', $v))
            ->when($r->verification, fn ($q, $v) => $q->where('status', $v))
            ->when($r->filled('available'), fn ($q) => $q->where('available', $r->boolean('available')));
        if ($r->query('format') === 'csv') {
            abort_unless($r->user()->hasPlatformPermission('exports.create'), 403);

            return Platform::csv('livreurs.csv', ['Livreur', 'Partenaire', 'Zone', 'Véhicule', 'Vérification', 'Disponible', 'Missions', 'Note', 'Restreint'],
                $q->cursor()->map(fn ($c) => [$c->user->name, $c->independent ? 'Indépendant' : $c->company?->trade_name, $c->zone, $c->vehicle, $c->status, $c->available ? 'oui' : 'non', $c->missions_count, $c->rating_x100 ? $c->rating_x100 / 100 : '', $c->restricted_at ? 'oui' : 'non']));
        }
        $p = $q->orderByDesc('id')->paginate(Platform::perPage($r));

        return response()->json([
            'kpis' => ['total' => CourierProfile::count(), 'approved' => CourierProfile::where('status', 'approved')->count(), 'pending' => CourierProfile::where('status', 'pending')->count(), 'online' => CourierProfile::where('available', true)->count(), 'restricted' => CourierProfile::whereNotNull('restricted_at')->count()],
            'zones' => CourierProfile::whereNotNull('zone')->distinct()->pluck('zone'),
            'data' => collect($p->items())->map(fn ($c) => $this->courier($c)),
            'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()],
        ]);
    }

    public function courier(CourierProfile $c): array
    {
        return ['id' => $c->public_id, 'name' => $c->user->name, 'company' => $c->independent ? 'Indépendant' : $c->company?->trade_name, 'company_id' => $c->independent ? null : $c->company?->public_id, 'zone' => $c->zone, 'vehicle' => $c->vehicle,
            'status' => $c->status, 'available' => $c->available, 'missions' => $c->missions_count, 'rating' => $c->rating_x100 ? $c->rating_x100 / 100 : null,
            'documents_status' => $c->documents_status, 'restricted' => (bool) $c->restricted_at, 'restriction_reason' => $c->restriction_reason];
    }

    public function restrictCourier(Request $r, CourierProfile $courier)
    {
        $d = $r->validate(['restrict' => 'required|boolean', 'reason' => 'required|string|min:5|max:1000']);
        $before = ['restricted' => (bool) $courier->restricted_at];
        $courier->update(['restricted_at' => $d['restrict'] ? now() : null, 'restriction_reason' => $d['restrict'] ? $d['reason'] : null, 'available' => $d['restrict'] ? false : $courier->available]);
        Platform::audit($r->user(), $d['restrict'] ? 'courier.restricted' : 'courier.unrestricted', 'courier', $courier->public_id, $before, ['restricted' => $d['restrict']], $d['reason'], $courier->company_id);
        Platform::emit('courier.availability_changed', 'courier', $courier->public_id, $courier->company_id, ['restricted' => $d['restrict']]);

        return response()->json(['data' => $this->courier($courier->load('user', 'company'))]);
    }

    // ---------------- S16 ----------------
    public function shippers(Request $r)
    {
        $type = $r->query('type', 'merchant');
        if ($type === 'customer') {
            $q = CustomerProfile::with('user:id,public_id,name')->when($r->status, fn ($q, $s) => $q->where('status', $s))
                ->when($r->q, fn ($q, $s) => $q->whereHas('user', fn ($w) => $w->where('name', 'like', "%$s%")));
            $p = $q->orderByDesc('id')->paginate(Platform::perPage($r));
            $rows = collect($p->items())->map(fn ($c) => $this->shipperRow('customer', $c->id, $c->user->public_id, $c->user->name, $c->status, $c->created_at, $r));
        } else {
            $q = MerchantOrganization::query()->when($r->status, fn ($q, $s) => $q->where('status', $s))->when($r->q, fn ($q, $s) => $q->where('name', 'like', "%$s%"));
            $p = $q->orderByDesc('id')->paginate(Platform::perPage($r));
            $rows = collect($p->items())->map(fn ($m) => $this->shipperRow('merchant', $m->id, $m->public_id, $m->name, $m->status, $m->created_at, $r));
        }
        if ($r->query('format') === 'csv') {
            abort_unless($r->user()->hasPlatformPermission('exports.create'), 403);

            return Platform::csv('expediteurs.csv', ['ID', 'Nom', 'Type', 'Livraisons', 'Dépenses XOF', 'État'], $rows->map(fn ($x) => [$x['id'], $x['name'], $x['type'], $x['shipments'], $x['spent_xof'], $x['status']]));
        }

        return response()->json([
            'kpis' => ['merchants' => MerchantOrganization::count(), 'customers' => CustomerProfile::count(), 'suspended' => MerchantOrganization::where('status', 'suspended')->count() + CustomerProfile::where('status', 'suspended')->count()],
            'data' => $rows, 'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()],
        ]);
    }

    private function shipperRow(string $type, int $id, string $publicId, string $name, string $status, $created, Request $r): array
    {
        $s = Shipment::where('owner_type', $type)->where('owner_id', $id);
        $full = $r->user()->hasPlatformPermission('shippers.suspend');

        return ['id' => $publicId, 'type' => $type, 'name' => $full ? $name : mb_substr($name, 0, 1).'***', 'shipments' => (clone $s)->count(), 'spent_xof' => (int) (clone $s)->where('payment_status', 'paid')->sum('price_xof'),
            'active_shipments' => (clone $s)->whereNotIn('status', ['DELIVERED', 'RETURNED', 'CANCELLED', 'DRAFT'])->count(), 'status' => $status, 'created_at' => $created];
    }

    public function suspendShipper(Request $r, string $type, string $id)
    {
        $d = $r->validate(['suspend' => 'required|boolean', 'reason' => 'required|string|min:5|max:1000']);
        if ($type === 'merchant') {
            $m = MerchantOrganization::where('public_id', $id)->firstOrFail();
        } elseif ($type === 'customer') {
            $m = CustomerProfile::whereHas('user', fn ($q) => $q->where('public_id', $id))->firstOrFail();
        } else {
            abort(404);
        }
        if ($d['suspend'] && $m->status === 'suspended') {
            throw DomainError::conflict('already_suspended', 'Déjà suspendu.');
        }
        $m->update(['status' => $d['suspend'] ? 'suspended' : 'active', 'suspended_at' => $d['suspend'] ? now() : null, 'suspension_reason' => $d['suspend'] ? $d['reason'] : null]);
        Platform::audit($r->user(), $type.($d['suspend'] ? '.suspended' : '.reactivated'), $type, $id, reason: $d['reason']);
        Platform::emit($type.'.status_changed', $type, $id, null, ['status' => $m->status]);

        return response()->json(['ok' => true, 'status' => $m->status]);
    }

    // ---------------- S17 ----------------
    public function shipments(Request $r)
    {
        $q = Shipment::with(['company:id,public_id,trade_name', 'courier.user:id,name'])
            ->when($r->q, fn ($q, $s) => $q->where('reference', 'like', "%$s%"))
            ->when($r->company, fn ($q, $c) => $q->whereHas('company', fn ($w) => $w->where('public_id', $c)))
            ->when($r->zone, fn ($q, $z) => $q->where('zone', $z))
            ->when($r->service, fn ($q, $s) => $q->where('service', $s))
            ->when($r->status, fn ($q, $s) => $q->whereIn('status', (array) $s))
            ->when($r->owner_type, fn ($q, $t) => $q->where('owner_type', $t))
            ->when($r->kind === 'station', fn ($q) => $q->whereNotNull('snapshot->station'))
            ->when($r->kind === 'group', fn ($q) => $q->whereNotNull('request_group_id'))
            ->when($r->owner, fn ($q, $o) => $q->where('owner_type', $r->owner_type)->where('owner_id', $r->owner_type === 'customer' ? CustomerProfile::whereHas('user', fn ($w) => $w->where('public_id', $o))->value('id') : MerchantOrganization::where('public_id', $o)->value('id')))
            ->when($r->from, fn ($q, $f) => $q->where('created_at', '>=', $f))
            ->when($r->to, fn ($q, $t) => $q->where('created_at', '<=', Carbon::parse($t)->endOfDay()));
        if ($r->query('format') === 'csv') {
            abort_unless($r->user()->hasPlatformPermission('exports.create'), 403);
            Platform::audit($r->user(), 'shipments.exported', 'shipment', null, after: $r->query());

            return Platform::csv('livraisons.csv', ['Référence', 'Partenaire', 'Livreur', 'Origine', 'Destination', 'Service', 'Prix XOF', 'État', 'Créée le'],
                $q->orderByDesc('id')->cursor()->map(fn ($s) => [$s->reference, $s->company?->trade_name, $s->courier?->user?->name, $s->origin_label, $s->destination_label, $s->service, $s->price_xof, self::STATUS_LABELS[$s->status] ?? $s->status, $s->created_at->toIso8601String()]));
        }
        $p = $q->orderByDesc('id')->paginate(Platform::perPage($r));
        $active = ['CONFIRMED', 'SEARCHING', 'ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF'];

        return response()->json([
            'kpis' => ['today' => Shipment::whereDate('created_at', today())->count(), 'active' => Shipment::whereIn('status', $active)->count(), 'delivered' => Shipment::where('status', 'DELIVERED')->count(), 'incidents' => Shipment::whereIn('status', ['FAILED_ATTEMPT', 'RETURN_PENDING', 'RETURNING'])->count()],
            'statuses' => self::STATUS_LABELS, 'zones' => Shipment::whereNotNull('zone')->distinct()->pluck('zone'), 'services' => Shipment::whereNotNull('service')->distinct()->pluck('service'),
            'data' => collect($p->items())->map(fn ($s) => $this->shipment($s)),
            'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()],
        ]);
    }

    public function showShipment(Request $r, Shipment $shipment)
    {
        $shipment->load(['company', 'courier.user', 'events']);
        $canFinance = $r->user()->hasPlatformPermission('reconciliation.read');

        return response()->json(['data' => $this->shipment($shipment) + [
            'timeline' => $shipment->events->map(fn ($e) => ['type' => $e->type, 'to' => $e->to_status, 'label' => self::STATUS_LABELS[$e->to_status] ?? $e->type, 'note' => $e->note, 'at' => $e->occurred_at]),
            'payment' => $canFinance ? ['status' => $shipment->payment_status, 'amount_xof' => $shipment->price_xof] : ['status' => $shipment->payment_status],
            'station' => Station::view(Station::of($shipment)),
            'proofs' => [], // les preuves (photo, signature) sont produites en phase L ; accès journalisé et soumis à motif
        ]]);
    }

    private function shipment(Shipment $s): array
    {
        return ['id' => $s->public_id, 'reference' => $s->reference, 'company' => $s->company?->trade_name, 'company_id' => $s->company?->public_id, 'owner_type' => $s->owner_type,
            'courier' => $s->courier?->user?->name, 'origin' => $s->origin_label, 'destination' => $s->destination_label, 'service' => $s->service, 'price_xof' => $s->price_xof,
            'status' => $s->status, 'status_label' => self::STATUS_LABELS[$s->status] ?? $s->status, 'created_at' => $s->created_at, 'updated_at' => $s->updated_at,
            'station_label' => isset($s->snapshot['station']) ? $s->snapshot['station']['company'].' → '.$s->snapshot['station']['city'] : null,
            'group_label' => isset($s->snapshot['group']) ? $s->snapshot['group']['reference'].' · colis '.$s->snapshot['group']['position'].'/'.$s->snapshot['group']['count'] : null];
    }

    // ---------------- Notifications (cloche) ----------------
    public function notifications(Request $r)
    {
        $q = InboxNotification::where('user_id', $r->user()->id);

        return response()->json(['unread' => (clone $q)->whereNull('read_at')->count(), 'data' => $q->latest('id')->limit(30)->get(['id', 'type', 'title', 'body', 'link', 'read_at', 'created_at'])]);
    }

    public function readNotifications(Request $r)
    {
        InboxNotification::where('user_id', $r->user()->id)->whereNull('read_at')->when($r->id, fn ($q, $id) => $q->whereKey($id))->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    /** Recherche globale de la topbar, limitée aux ressources autorisées. */
    public function search(Request $r)
    {
        $s = trim((string) $r->query('q'));
        if (mb_strlen($s) < 2) {
            return response()->json(['data' => []]);
        }
        $u = $r->user();
        $out = [];
        if ($u->hasPlatformPermission('partners.read')) {
            foreach (DeliveryCompany::where('trade_name', 'like', "%$s%")->limit(5)->get() as $c) {
                $out[] = ['type' => 'Partenaire', 'label' => $c->trade_name, 'to' => '/partenaires/'.$c->public_id];
            }
        }
        if ($u->hasPlatformPermission('shipments.read')) {
            foreach (Shipment::where('reference', 'like', "%$s%")->limit(5)->get() as $x) {
                $out[] = ['type' => 'Livraison', 'label' => $x->reference, 'to' => '/livraisons?q='.$x->reference];
            }
        }
        if ($u->hasPlatformPermission('tickets.read')) {
            foreach (Ticket::where('reference', 'like', "%$s%")->orWhere('subject', 'like', "%$s%")->limit(5)->get() as $t) {
                $out[] = ['type' => 'Ticket', 'label' => $t->reference.' — '.$t->subject, 'to' => '/tickets/'.$t->public_id];
            }
        }
        if ($u->hasPlatformPermission('disputes.read')) {
            foreach (Dispute::where('reference', 'like', "%$s%")->limit(5)->get() as $d) {
                $out[] = ['type' => 'Litige', 'label' => $d->reference, 'to' => '/litiges/'.$d->public_id];
            }
        }

        return response()->json(['data' => $out]);
    }
}
