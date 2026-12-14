<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Domain\Dispatch;
use App\Domain\Pricing;
use App\Domain\ShipmentFlow;
use App\Domain\TenantFinance;
use App\Models\Assignment;
use App\Models\Claim;
use App\Models\CodCollection;
use App\Models\CourierPosition;
use App\Models\CourierProfile;
use App\Models\Incident;
use App\Models\IncidentEvent;
use App\Models\MerchantRelation;
use App\Models\Proof;
use App\Models\Refund;
use App\Models\Shipment;
use App\Models\Tour;
use App\Models\TourStop;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Platform;
use App\Support\Tenant;
use App\Support\Tracking;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** D02 vue d'ensemble, D03 carte, D04–D07 missions/attribution/incidents, D29 retours, D30 tournées. */
class OpsController extends TenantController
{
    private const DONE = ['DELIVERED', 'CANCELLED', 'RETURNED'];

    public function dashboard(Request $r)
    {
        $cid = $this->cid($r);
        $base = fn () => Shipment::where('company_id', $cid);
        $today = $base()->whereDate('created_at', today());
        $deliveredToday = $base()->where('status', 'DELIVERED')->whereDate('delivered_at', today());
        $onTime = (clone $deliveredToday)->whereNotNull('due_at')->whereColumn('delivered_at', '<=', 'due_at')->count();
        $withDue = (clone $deliveredToday)->whereNotNull('due_at')->count();
        $stale = (int) Tenant::setting($cid, 'dispatch', 'gps_stale_minutes', 5);
        $online = CourierProfile::where('company_id', $cid)->where('status', 'approved')->where('available', true)
            ->whereIn('id', CourierPosition::where('recorded_at', '>=', now()->subMinutes($stale))->select('courier_id'))->count();
        $hourly = array_fill(0, 24, 0);
        foreach ((clone $today)->get(['created_at']) as $s) {
            $hourly[(int) $s->created_at->timezone('Africa/Abidjan')->format('G')]++;
        }
        $services = $base()->whereDate('created_at', '>=', today()->subDays(29))->selectRaw('service, count(*) n')->groupBy('service')->pluck('n', 'service');
        $active = $base()->whereNotIn('status', self::DONE)->whereNotIn('status', ['DRAFT', 'QUOTED'])->with('courier.user:id,name')->orderBy('due_at')->limit(8)->get();

        return response()->json([
            'kpis' => [
                'missions_today' => (clone $today)->count(),
                'punctuality' => $withDue ? round(100 * $onTime / $withDue, 1) : null, 'punctuality_base' => $withDue,
                'couriers_online' => $online, 'couriers_total' => CourierProfile::where('company_id', $cid)->where('status', 'approved')->count(),
                'claims_open' => Claim::where('company_id', $cid)->whereIn('status', ['open', 'awaiting_info'])->count(),
                'yesterday' => $base()->whereDate('created_at', today()->subDay())->count(),
            ],
            'hourly' => $hourly, 'services' => $services,
            'active' => $active->map(fn ($s) => $this->shipmentRow($s)),
            'todo' => [
                'unassigned' => $base()->whereIn('status', ['CONFIRMED', 'SEARCHING'])->count(),
                'incidents' => Incident::where('company_id', $cid)->where('status', '!=', 'resolved')->count(),
                'validations' => CourierProfile::where('company_id', $cid)->where('status', 'pending')->count(),
                'claims' => Claim::where('company_id', $cid)->where('status', 'open')->count(),
                'merchants' => MerchantRelation::where('company_id', $cid)->where('status', 'pending')->count(),
            ],
        ]);
    }

    public function search(Request $r)
    {
        $q = trim((string) $r->query('q'));
        if (mb_strlen($q) < 2) {
            return response()->json(['data' => []]);
        }
        $cid = $this->cid($r);
        $out = Shipment::where('company_id', $cid)->where('reference', 'like', "%$q%")->limit(5)->get()->map(fn ($s) => ['type' => 'Mission', 'label' => $s->reference.' — '.(self::STATUS_LABELS[$s->status] ?? $s->status), 'to' => '/missions/'.$s->public_id]);
        if ($this->can($r, 'couriers.read')) {
            $out = $out->merge(CourierProfile::where('company_id', $cid)->whereHas('user', fn ($w) => $w->where('name', 'like', "%$q%"))->with('user:id,name')->limit(5)->get()->map(fn ($c) => ['type' => 'Livreur', 'label' => $c->user->name, 'to' => '/livreurs/'.$c->public_id]));
        }
        if ($this->can($r, 'incidents.read')) {
            $out = $out->merge(Incident::where('company_id', $cid)->where('reference', 'like', "%$q%")->limit(3)->get()->map(fn ($i) => ['type' => 'Incident', 'label' => $i->reference, 'to' => '/incidents?ref='.$i->reference]));
        }

        return response()->json(['data' => $out->values()]);
    }

    /** D03 — positions réelles horodatées des livreurs en service et missions actives géolocalisées. */
    public function map(Request $r)
    {
        $cid = $this->cid($r);
        $stale = (int) Tenant::setting($cid, 'dispatch', 'gps_stale_minutes', 5);
        $couriers = CourierProfile::where('company_id', $cid)->where('status', 'approved')
            ->when($r->vehicle, fn ($q, $v) => $q->where('vehicle', $v))->with('user:id,name')->get()
            ->map(function ($c) use ($stale) {
                $p = Dispatch::lastPosition($c->id);
                $active = Assignment::where('courier_id', $c->id)->whereNotNull('active_shipment_id')->count();
                if (! $p || (! $c->available && ! $active)) {
                    return null; // hors service : position non exposée
                }

                return ['id' => $c->public_id, 'name' => $c->user?->name, 'vehicle' => $c->vehicle, 'lat' => (float) $p->lat, 'lng' => (float) $p->lng, 'accuracy_m' => $p->accuracy_m, 'at' => $p->recorded_at, 'stale' => $p->recorded_at->lt(now()->subMinutes($stale)), 'active_missions' => $active];
            })->filter()->values();
        $missions = Shipment::where('company_id', $cid)->whereIn('status', ShipmentFlow::ACTIVE)
            ->when($r->zone, fn ($q, $z) => $q->where('zone', $z))->when($r->service, fn ($q, $s) => $q->where('service', $s))
            ->when($r->status, fn ($q, $s) => $q->whereIn('status', (array) $s))
            ->with('courier.user:id,name')->orderBy('due_at')->limit(200)->get();
        $board = Tracking::board($missions->pluck('id')->all());
        $missions = $missions->map(fn ($s) => $this->shipmentRow($s) + ['o' => $s->origin_lat !== null ? [(float) $s->origin_lat, (float) $s->origin_lng] : null, 'd' => $s->dest_lat !== null ? [(float) $s->dest_lat, (float) $s->dest_lng] : null,
            'gps' => $board[$s->id] ?? null]);

        return response()->json(['couriers' => $couriers, 'missions' => $missions, 'synced_at' => now(), 'maps_configured' => Pricing::mapsAvailable(), 'stale_minutes' => $stale,
            'zones' => Shipment::where('company_id', $cid)->whereNotNull('zone')->distinct()->pluck('zone')]);
    }

    /** D04 — liste filtrée, paginée, triée ; export CSV mêmes filtres. */
    public function missions(Request $r)
    {
        $cid = $this->cid($r);
        $tabs = ['unassigned' => ['CONFIRMED', 'SEARCHING'], 'in_progress' => ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF', 'RESCHEDULED'], 'delivered' => ['DELIVERED'], 'incidents' => null];
        $sorts = ['reference', 'created_at', 'due_at', 'price_xof', 'status'];
        $sort = in_array($r->query('sort'), $sorts, true) ? $r->query('sort') : 'created_at';
        $dir = $r->query('dir') === 'asc' ? 'asc' : 'desc';
        $q = Shipment::where('company_id', $cid)->whereNotIn('status', ['DRAFT', 'QUOTED'])->with('courier.user:id,name')
            ->when($r->tab && array_key_exists($r->tab, $tabs), function ($q) use ($r, $tabs) {
                return $r->tab === 'incidents' ? $q->where(fn ($w) => $w->where('incident_open', true)->orWhereIn('status', ['FAILED_ATTEMPT', 'RETURN_PENDING', 'RETURNING'])) : $q->whereIn('status', $tabs[$r->tab]);
            })
            ->when($r->q, fn ($q, $s) => $q->where(fn ($w) => $w->where('reference', 'like', "%$s%")->orWhere('recipient_name', 'like', "%$s%")->orWhere('sender_name', 'like', "%$s%")))
            ->when($r->status, fn ($q, $s) => $q->whereIn('status', (array) $s))
            ->when($r->zone, fn ($q, $z) => $q->where('zone', $z))->when($r->service, fn ($q, $s) => $q->where('service', $s))
            ->when($r->courier, fn ($q, $c) => $q->whereHas('courier', fn ($w) => $w->where('public_id', $c)))
            ->when($r->from, fn ($q, $f) => $q->where('created_at', '>=', Carbon::parse($f)->startOfDay()))
            ->when($r->to, fn ($q, $t) => $q->where('created_at', '<=', Carbon::parse($t)->endOfDay()))
            ->orderBy($sort, $dir)->orderByDesc('id');
        if ($r->query('format') === 'csv') {
            return $this->csv($r, 'missions.csv', ['Référence', 'Expéditeur', 'Destinataire', 'Livreur', 'Origine', 'Destination', 'Service', 'Prix XOF', 'COD XOF', 'État', 'Échéance', 'Créée le'],
                $q->cursor()->map(function ($s) {
                    $x = $this->shipmentRow($s);

                    return [$x['reference'], $x['sender'], $x['recipient'], $x['courier'], $x['origin'], $x['destination'], $x['service'], $x['price_xof'], $x['cod_xof'], $x['status_label'], $s->due_at?->toIso8601String(), $s->created_at->toIso8601String()];
                }), 'missions.exported');
        }
        $p = $q->paginate(Platform::perPage($r));
        $all = Shipment::where('company_id', $cid)->whereNotIn('status', ['DRAFT', 'QUOTED']);

        return response()->json([
            'kpis' => ['total' => (clone $all)->count(), 'unassigned' => (clone $all)->whereIn('status', $tabs['unassigned'])->count(), 'in_progress' => (clone $all)->whereIn('status', $tabs['in_progress'])->count(),
                'delivered_today' => (clone $all)->where('status', 'DELIVERED')->whereDate('delivered_at', today())->count(), 'incidents' => (clone $all)->where('incident_open', true)->count()],
            'zones' => Shipment::where('company_id', $cid)->whereNotNull('zone')->distinct()->pluck('zone'),
            'services' => Shipment::where('company_id', $cid)->whereNotNull('service')->distinct()->pluck('service'),
            'statuses' => self::STATUS_LABELS,
            'data' => collect($p->items())->map(fn ($s) => $this->shipmentRow($s)), 'meta' => $this->meta($p),
        ]);
    }

    /** D05 — snapshot, chronologie, preuves, paiement (selon droits), incidents, journal. */
    public function show(Request $r, string $id)
    {
        $s = $this->shipment($r, $id)->load(['courier.user:id,name,phone', 'events']);
        $finance = $this->can($r, 'refunds.read');
        $actors = User::whereIn('id', $s->events->where('actor_type', 'staff')->pluck('actor_id'))->pluck('name', 'id');

        return response()->json(['data' => $this->shipmentRow($s) + [
            'origin_label' => $s->origin_label, 'destination_label' => $s->destination_label,
            'sender_phone' => Platform::mask($s->sender_phone), 'recipient_phone' => Platform::mask($s->recipient_phone),
            'weight_g' => $s->weight_g, 'declared_value_xof' => $s->declared_value_xof, 'attempts' => $s->attempts,
            'cancel_reason' => $s->cancel_reason, 'return_reason' => $s->return_reason, 'return_address' => $s->return_address,
            'courier_phone' => Platform::mask($s->courier?->user?->phone), 'courier_vehicle' => $s->courier?->vehicle,
            'snapshot' => ['service' => $s->snapshot['service'] ?? null, 'quote' => $s->snapshot['quote'] ?? null, 'proof_policy' => $s->snapshot['proof_policy'] ?? []],
            'payment' => $finance ? ['status' => $s->payment_status, 'paid_xof' => (int) $s->paid_xof, 'refundable_xof' => TenantFinance::refundable($s), 'cod_status' => $s->cod_status,
                'refunds' => Refund::where('shipment_id', $s->id)->get(['public_id', 'reference', 'amount_xof', 'status'])] : ['status' => $s->payment_status, 'cod_status' => $s->cod_status],
            'timeline' => $s->events->map(fn ($e) => ['type' => $e->type, 'to' => $e->to_status, 'label' => self::STATUS_LABELS[$e->to_status] ?? $e->type, 'note' => $e->note, 'at' => $e->occurred_at,
                'actor' => $e->actor_type === 'staff' ? ($actors[$e->actor_id] ?? 'Équipe') : ($e->actor_type === 'courier' ? 'Livreur' : ($e->actor_type === 'system' ? 'Système' : 'Expéditeur'))]),
            'proofs' => Proof::where('shipment_id', $s->id)->orderBy('created_at')->get()->map(fn ($p) => ['id' => $p->public_id, 'stage' => $p->stage, 'type' => $p->type, 'has_file' => (bool) $p->path, 'at' => $p->created_at]),
            'incidents' => Incident::where('shipment_id', $s->id)->latest('id')->get(['public_id', 'reference', 'type', 'priority', 'status', 'created_at']),
            'can_cancel' => in_array($s->status, ShipmentFlow::BEFORE_COLLECTION, true),
            'can_assign' => in_array($s->status, Dispatch::ASSIGNABLE, true),
        ]]);
    }

    public function proof(Request $r, string $id, string $proof)
    {
        $s = $this->shipment($r, $id);
        $p = Proof::where('shipment_id', $s->id)->where('public_id', $proof)->whereNotNull('path')->firstOrFail();
        Tenant::audit($r, 'proof.viewed', 'shipment', $s->reference, after: ['proof' => $p->public_id]);

        return Storage::disk('local')->download($p->path, $s->reference.'-'.$p->stage.'.'.pathinfo($p->path, PATHINFO_EXTENSION));
    }

    /** Actions de commande explicites sur une mission. */
    public function action(Request $r, string $id)
    {
        $s = $this->shipment($r, $id);
        $d = $r->validate([
            'action' => 'required|in:cancel,incident,reschedule,return,confirm_return',
            'reason' => 'nullable|string|max:2000', 'version' => 'nullable|integer',
            'type' => 'nullable|string|max:40', 'priority' => 'nullable|in:low,normal,high,urgent',
            'slot' => 'nullable|date|after:now', 'return_address' => 'nullable|string|max:255',
            'proof' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:8192',
        ]);
        $u = $r->user();
        $before = ['status' => $s->status];
        switch ($d['action']) {
            case 'cancel':
                $this->requirePerm($r, 'missions.cancel');
                if (mb_strlen(trim($d['reason'] ?? '')) < 5) {
                    throw DomainError::rule('reason_required', 'Motif d\'annulation obligatoire.');
                }
                $s = ShipmentFlow::cancel($s, $u, $d['reason'], $d['version'] ?? null);
                break;
            case 'incident':
                $this->requirePerm($r, 'incidents.manage');
                if (mb_strlen(trim($d['reason'] ?? '')) < 5) {
                    throw DomainError::rule('reason_required', 'Description obligatoire.');
                }
                $i = ShipmentFlow::openIncident($s, $d['type'] ?? 'other', $d['priority'] ?? 'normal', $d['reason'], 'staff', $u->id);
                Tenant::audit($r, 'incident.opened', 'incident', $i->reference, after: ['shipment' => $s->reference]);

                return response()->json(['data' => ['incident' => $i->public_id, 'reference' => $i->reference]], 201);
            case 'reschedule':
                $this->requirePerm($r, 'missions.assign');
                if (empty($d['slot'])) {
                    throw DomainError::rule('slot_required', 'Choisissez un créneau futur.');
                }
                $s = DB::transaction(function () use ($s, $d, $u) {
                    $s = ShipmentFlow::lock($s, $d['version'] ?? null);
                    if ($s->status !== 'FAILED_ATTEMPT') {
                        throw DomainError::conflict('invalid_transition', 'Relivraison possible après une tentative échouée.');
                    }

                    return ShipmentFlow::move($s, 'RESCHEDULED', 'rescheduled', 'staff', $u->id, 'Nouveau créneau '.Carbon::parse($d['slot'])->timezone('Africa/Abidjan')->format('d/m/Y H:i'), ['due_at' => Carbon::parse($d['slot'])]);
                });
                break;
            case 'return':
                $this->requirePerm($r, 'missions.assign');
                if (mb_strlen(trim($d['reason'] ?? '')) < 5) {
                    throw DomainError::rule('reason_required', 'Motif du retour obligatoire.');
                }
                $s = DB::transaction(function () use ($s, $d, $u) {
                    $s = ShipmentFlow::lock($s, $d['version'] ?? null);
                    if (! in_array($s->status, ['FAILED_ATTEMPT', 'RESCHEDULED', 'COLLECTED'], true)) {
                        throw DomainError::conflict('invalid_transition', 'Retour possible uniquement pour un colis collecté non livré.');
                    }
                    // Le colis reste sous la garde du livreur actif : son attribution passe en retour.
                    Assignment::where('active_shipment_id', $s->id)->update(['kind' => 'return']);

                    return ShipmentFlow::move($s, 'RETURN_PENDING', 'return_requested', 'staff', $u->id, $d['reason'], ['return_reason' => $d['reason'], 'return_address' => ($d['return_address'] ?? null) ?: $s->origin_label]);
                });
                break;
            case 'confirm_return':
                $this->requirePerm($r, 'missions.assign');
                if (! $r->hasFile('proof')) {
                    throw DomainError::rule('proof_required', 'Preuve de retour obligatoire (photo ou reçu signé).');
                }
                $s = DB::transaction(function () use ($s, $d, $u, $r) {
                    $s = ShipmentFlow::lock($s, $d['version'] ?? null);
                    if ($s->status !== 'RETURNING') {
                        throw DomainError::conflict('invalid_transition', 'Confirmation possible quand le retour est en cours.');
                    }
                    ShipmentFlow::storeProof($s, 'return', 'receipt', $r->file('proof'), 'staff', $u->id);
                    ShipmentFlow::releaseActive($s, 'Retour effectué', 'completed');
                    CodCollection::where('shipment_id', $s->id)->where('status', 'expected')->update(['status' => 'cancelled']);

                    return ShipmentFlow::move($s, 'RETURNED', 'returned', 'staff', $u->id, $d['reason'] ?? null, ['incident_open' => false]);
                });
                Incident::where('shipment_id', $s->id)->where('status', '!=', 'resolved')->update(['status' => 'resolved', 'resolution' => 'Colis retourné à l\'expéditeur', 'resolved_at' => now()]);
                break;
        }
        Tenant::audit($r, 'mission.'.$d['action'], 'shipment', $s->reference, $before, ['status' => $s->status], $d['reason'] ?? null);

        return response()->json(['data' => ['status' => $s->status, 'version' => $s->version]]);
    }

    /** D06 — candidats éligibles. */
    public function candidates(Request $r, string $id)
    {
        $s = $this->shipment($r, $id)->load('courier.user:id,name');
        $c = collect(Dispatch::candidates($s))
            ->when($r->vehicle, fn ($x, $v) => $x->where('vehicle', $v))->when($r->zone, fn ($x, $z) => $x->where('zone', $z));

        return response()->json(['mission' => $this->shipmentRow($s) + ['origin_label' => $s->origin_label, 'destination_label' => $s->destination_label, 'weight_g' => $s->weight_g],
            'data' => $c->values(), 'assignable' => in_array($s->status, Dispatch::ASSIGNABLE, true)]);
    }

    public function assign(Request $r, string $id)
    {
        $d = $r->validate(['courier' => 'required|string|max:64', 'version' => 'required|integer', 'reason' => 'nullable|string|max:500']);
        $s = $this->shipment($r, $id);
        $c = CourierProfile::where('company_id', $this->cid($r))->where('public_id', $d['courier'])->firstOrFail();
        $before = ['courier' => $s->courier?->public_id, 'status' => $s->status];
        $s = Dispatch::assign($s, $c, $r->user(), $d['version'], $d['reason'] ?? null);
        Tenant::audit($r, $before['courier'] ? 'mission.reassigned' : 'mission.assigned', 'shipment', $s->reference, $before, ['courier' => $c->public_id, 'status' => $s->status], $d['reason'] ?? null);

        return response()->json(['data' => ['status' => $s->status, 'version' => $s->version, 'courier' => $c->user?->name]]);
    }

    // ---------- D07 incidents ----------
    public function incidents(Request $r)
    {
        $cid = $this->cid($r);
        $q = Incident::where('company_id', $cid)
            ->when($r->status, fn ($q, $s) => $q->whereIn('status', (array) $s), fn ($q) => $q->where('status', '!=', 'resolved'))
            ->when($r->type, fn ($q, $t) => $q->where('type', $t))->when($r->priority, fn ($q, $p) => $q->where('priority', $p))
            ->when($r->ref, fn ($q, $x) => $q->where('reference', $x))
            ->when($r->assignee === 'me', fn ($q) => $q->where('assignee_id', $r->user()->id))
            ->when($r->zone, fn ($q, $z) => $q->whereIn('shipment_id', Shipment::where('company_id', $cid)->where('zone', $z)->select('id')))
            ->orderByRaw("case priority when 'urgent' then 0 when 'high' then 1 when 'normal' then 2 else 3 end")->orderBy('created_at');
        $p = $q->paginate(Platform::perPage($r));
        $users = User::whereIn('id', collect($p->items())->pluck('assignee_id')->filter())->pluck('name', 'id');
        $ships = Shipment::whereIn('id', collect($p->items())->pluck('shipment_id'))->get()->keyBy('id');
        $open = Incident::where('company_id', $cid)->where('status', '!=', 'resolved');

        return response()->json([
            'kpis' => ['open' => (clone $open)->count(), 'urgent' => (clone $open)->whereIn('priority', ['urgent', 'high'])->count(), 'late' => Shipment::where('company_id', $cid)->whereNotIn('status', self::DONE)->where('due_at', '<', now())->count()],
            'types' => Incident::where('company_id', $cid)->distinct()->pluck('type'),
            'data' => collect($p->items())->map(fn ($i) => ['id' => $i->public_id, 'reference' => $i->reference, 'type' => $i->type, 'priority' => $i->priority, 'status' => $i->status, 'description' => $i->description,
                'assignee' => $users[$i->assignee_id] ?? null, 'mine' => $i->assignee_id === $r->user()->id, 'age_minutes' => (int) $i->created_at->diffInMinutes(now()),
                'shipment' => ['id' => $ships[$i->shipment_id]->public_id ?? null, 'reference' => $ships[$i->shipment_id]->reference ?? null, 'status' => $ships[$i->shipment_id]->status ?? null, 'version' => $ships[$i->shipment_id]->version ?? null]]),
            'meta' => $this->meta($p),
        ]);
    }

    public function incident(Request $r, string $id)
    {
        $i = Incident::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        $ev = IncidentEvent::where('incident_id', $i->id)->orderBy('id')->get();
        $names = User::whereIn('id', $ev->pluck('actor_id')->filter())->pluck('name', 'id');
        $s = Shipment::find($i->shipment_id);

        return response()->json(['data' => ['id' => $i->public_id, 'reference' => $i->reference, 'type' => $i->type, 'priority' => $i->priority, 'status' => $i->status, 'description' => $i->description, 'resolution' => $i->resolution,
            'shipment' => $this->shipmentRow($s), 'proofs' => Proof::where('shipment_id', $s->id)->get()->map(fn ($p) => ['id' => $p->public_id, 'stage' => $p->stage, 'type' => $p->type, 'has_file' => (bool) $p->path, 'at' => $p->created_at]),
            'events' => $ev->map(fn ($e) => ['type' => $e->type, 'body' => $e->body, 'actor' => $names[$e->actor_id] ?? 'Système/livreur', 'at' => $e->created_at])]]);
    }

    public function incidentAction(Request $r, string $id)
    {
        $this->requirePerm($r, 'incidents.manage');
        $i = Incident::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        $d = $r->validate(['action' => 'required|in:take,comment,resolve', 'body' => 'nullable|string|max:2000']);
        if ($i->status === 'resolved') {
            throw DomainError::conflict('incident_resolved', 'Incident déjà résolu.');
        }
        if ($d['action'] === 'take') {
            $i->update(['assignee_id' => $r->user()->id, 'status' => 'in_progress']);
        } elseif ($d['action'] === 'comment') {
            if (! trim($d['body'] ?? '')) {
                throw DomainError::rule('body_required', 'Commentaire vide.');
            }
        } else {
            if (mb_strlen(trim($d['body'] ?? '')) < 5) {
                throw DomainError::rule('reason_required', 'Motif de résolution obligatoire.');
            }
            $i->update(['status' => 'resolved', 'resolution' => $d['body'], 'resolved_at' => now()]);
            if (! Incident::where('shipment_id', $i->shipment_id)->where('status', '!=', 'resolved')->exists()) {
                Shipment::whereKey($i->shipment_id)->update(['incident_open' => false]);
            }
            Platform::emit('incident.resolved', 'incident', $i->public_id, $i->company_id);
        }
        IncidentEvent::create(['incident_id' => $i->id, 'type' => $d['action'] === 'take' ? 'taken' : ($d['action'] === 'comment' ? 'comment' : 'resolved'), 'body' => $d['body'] ?? null, 'actor_id' => $r->user()->id]);
        Tenant::audit($r, 'incident.'.$d['action'], 'incident', $i->reference, reason: $d['body'] ?? null);

        return response()->json(['data' => ['status' => $i->status]]);
    }

    // ---------- D29 retours ----------
    public function returns(Request $r)
    {
        $cid = $this->cid($r);
        $q = Shipment::where('company_id', $cid)->whereIn('status', $r->status ? (array) $r->status : ['RETURN_PENDING', 'RETURNING', 'RETURNED'])
            ->when($r->q, fn ($q, $s) => $q->where('reference', 'like', "%$s%"))->with('courier.user:id,name')->orderByDesc('updated_at');
        $p = $q->paginate(Platform::perPage($r));
        $base = Shipment::where('company_id', $cid);

        return response()->json([
            'kpis' => ['pending' => (clone $base)->where('status', 'RETURN_PENDING')->count(), 'returning' => (clone $base)->where('status', 'RETURNING')->count(), 'returned' => (clone $base)->where('status', 'RETURNED')->count()],
            'data' => collect($p->items())->map(fn ($s) => $this->shipmentRow($s) + ['return_reason' => $s->return_reason, 'return_address' => $s->return_address, 'has_courier' => (bool) $s->courier_id]),
            'meta' => $this->meta($p),
        ]);
    }

    // ---------- D30 tournées ----------
    public function tours(Request $r)
    {
        $cid = $this->cid($r);
        $q = Tour::where('company_id', $cid)->when($r->day, fn ($q, $d) => $q->whereDate('day', $d))->when($r->zone, fn ($q, $z) => $q->where('zone', $z))
            ->when($r->courier, fn ($q, $c) => $q->whereIn('courier_id', CourierProfile::where('public_id', $c)->select('id')))->orderByDesc('day')->orderByDesc('id');
        $p = $q->paginate(Platform::perPage($r));

        return response()->json(['data' => collect($p->items())->map(fn ($t) => $this->tourRow($t)), 'meta' => $this->meta($p),
            'available' => Shipment::where('company_id', $cid)->whereIn('status', ['CONFIRMED', 'SEARCHING', 'ASSIGNED', 'RESCHEDULED'])
                ->whereNotIn('id', TourStop::whereIn('tour_id', Tour::where('company_id', $cid)->whereIn('status', ['draft', 'assigned', 'in_progress'])->select('id'))->select('shipment_id'))
                ->limit(100)->get()->map(fn ($s) => $this->shipmentRow($s))]);
    }

    private function tourRow(Tour $t): array
    {
        $stops = TourStop::where('tour_id', $t->id)->orderBy('position')->get();
        $ships = Shipment::whereIn('id', $stops->pluck('shipment_id'))->get()->keyBy('id');
        $c = $t->courier_id ? CourierProfile::with('user:id,name')->find($t->courier_id) : null;
        $pts = $stops->map(function ($st) use ($ships) {
            $s = $ships[$st->shipment_id];

            return $st->kind === 'pickup' ? [$s->origin_lat, $s->origin_lng] : [$s->dest_lat, $s->dest_lng];
        });
        $dist = null;
        if ($pts->every(fn ($p) => $p[0] !== null)) {
            $dist = 0;
            for ($i = 1; $i < $pts->count(); $i++) {
                $dist += Dispatch::haversine((float) $pts[$i - 1][0], (float) $pts[$i - 1][1], (float) $pts[$i][0], (float) $pts[$i][1]);
            }
        }

        return ['id' => $t->public_id, 'reference' => $t->reference, 'day' => $t->day->toDateString(), 'zone' => $t->zone, 'status' => $t->status, 'version' => $t->version,
            'courier' => $c?->user?->name, 'courier_id' => $c?->public_id, 'vehicle' => $c?->vehicle, 'distance_m' => $dist, 'load' => $ships->count(),
            'stops' => $stops->map(fn ($st) => ['id' => $st->id, 'kind' => $st->kind, 'position' => $st->position, 'status' => $st->status, 'shipment' => $ships[$st->shipment_id]->public_id, 'reference' => $ships[$st->shipment_id]->reference,
                'label' => $st->kind === 'pickup' ? ($ships[$st->shipment_id]->origin_commune ?: $ships[$st->shipment_id]->origin_label) : ($ships[$st->shipment_id]->destination_commune ?: $ships[$st->shipment_id]->destination_label),
                'lat' => $st->kind === 'pickup' ? $ships[$st->shipment_id]->origin_lat : $ships[$st->shipment_id]->dest_lat, 'lng' => $st->kind === 'pickup' ? $ships[$st->shipment_id]->origin_lng : $ships[$st->shipment_id]->dest_lng])];
    }

    /** Valide l'ordre : collecte avant remise pour chaque envoi ; arrêts terminés non déplacés. */
    private function validateOrder(array $stops, ?Tour $existing = null): void
    {
        $seen = [];
        foreach ($stops as $i => $st) {
            if ($st['kind'] === 'dropoff' && ! isset($seen[$st['shipment']]) && ($st['needs_pickup'] ?? true)) {
                throw DomainError::rule('order_invalid', 'La collecte doit précéder la remise pour chaque envoi.');
            }
            if ($st['kind'] === 'pickup') {
                $seen[$st['shipment']] = true;
            }
        }
        if ($existing) {
            foreach (TourStop::where('tour_id', $existing->id)->where('status', 'done')->get() as $done) {
                $idx = collect($stops)->search(fn ($x) => $x['shipment'] === Shipment::whereKey($done->shipment_id)->value('public_id') && $x['kind'] === $done->kind);
                if ($idx === false || $idx + 1 !== $done->position) {
                    throw DomainError::rule('done_stop_moved', 'Un arrêt terminé ne peut pas être déplacé.');
                }
            }
        }
    }

    private function buildStops(Request $r, array $order, ?Tour $existing = null): array
    {
        $cid = $this->cid($r);
        $out = [];
        foreach ($order as $o) {
            $s = Shipment::where('company_id', $cid)->where('public_id', $o['shipment'])->firstOrFail();
            $collected = ! in_array($s->status, ShipmentFlow::BEFORE_COLLECTION, true);
            $keptDone = $existing && TourStop::where(['tour_id' => $existing->id, 'shipment_id' => $s->id, 'kind' => 'pickup', 'status' => 'done'])->exists();
            if ($o['kind'] === 'pickup' && $collected && ! $keptDone) {
                continue; // déjà collecté : seule la remise reste à planifier
            }
            $out[] = ['shipment' => $s->public_id, 'id' => $s->id, 'kind' => $o['kind'], 'needs_pickup' => ! $collected];
        }

        return $out;
    }

    public function saveTour(Request $r, ?string $id = null)
    {
        $d = $r->validate(['day' => 'required|date', 'zone' => 'nullable|string|max:80', 'stops' => 'required|array|min:1|max:60',
            'stops.*.shipment' => 'required|string', 'stops.*.kind' => 'required|in:pickup,dropoff', 'version' => 'nullable|integer']);
        $cid = $this->cid($r);
        $tour = $id ? Tour::where('company_id', $cid)->where('public_id', $id)->firstOrFail() : null;
        if ($tour && $tour->status === 'done') {
            throw DomainError::conflict('tour_done', 'Tournée terminée.');
        }
        if ($tour && isset($d['version']) && (int) $d['version'] !== (int) $tour->version) {
            throw DomainError::conflict('stale_version', 'Tournée modifiée entre-temps.');
        }
        $stops = $this->buildStops($r, $d['stops'], $tour);
        $this->validateOrder($stops, $tour);
        $tour = DB::transaction(function () use ($tour, $d, $cid, $stops, $r) {
            $tour ??= Tour::create(['reference' => Platform::reference('TRN', 'tours'), 'company_id' => $cid, 'day' => $d['day'], 'zone' => $d['zone'] ?? null, 'status' => 'draft', 'created_by' => $r->user()->id]);
            $done = TourStop::where('tour_id', $tour->id)->where('status', 'done')->get()->keyBy(fn ($x) => $x->shipment_id.$x->kind);
            TourStop::where('tour_id', $tour->id)->delete();
            foreach ($stops as $i => $st) {
                TourStop::create(['tour_id' => $tour->id, 'shipment_id' => $st['id'], 'kind' => $st['kind'], 'position' => $i + 1, 'status' => isset($done[$st['id'].$st['kind']]) ? 'done' : 'pending']);
            }
            $tour->update(['day' => $d['day'], 'zone' => $d['zone'] ?? $tour->zone, 'version' => $tour->wasRecentlyCreated ? 1 : $tour->version + 1]);

            return $tour;
        });
        Tenant::audit($r, $id ? 'tour.updated' : 'tour.created', 'tour', $tour->reference, after: ['stops' => count($stops), 'version' => $tour->version]);
        if ($tour->courier_id && ($c = CourierProfile::with('user')->find($tour->courier_id))?->user) {
            Tenant::notifyUser($c->user, 'tour', 'Tournée '.$tour->reference.' mise à jour (version '.$tour->version.')');
        }

        return response()->json(['data' => $this->tourRow($tour->fresh())], $id ? 200 : 201);
    }

    /** Attribue la tournée : chaque mission non encore attribuée est attribuée au livreur (transaction atomique par mission). */
    public function assignTour(Request $r, string $id)
    {
        $d = $r->validate(['courier' => 'required|string', 'version' => 'required|integer']);
        $cid = $this->cid($r);
        $tour = Tour::where('company_id', $cid)->where('public_id', $id)->firstOrFail();
        if ((int) $tour->version !== $d['version']) {
            throw DomainError::conflict('stale_version', 'Tournée modifiée entre-temps.');
        }
        $c = CourierProfile::where('company_id', $cid)->where('public_id', $d['courier'])->firstOrFail();
        $ids = TourStop::where('tour_id', $tour->id)->distinct()->pluck('shipment_id');
        $assigned = 0;
        $skipped = [];
        foreach (Shipment::whereIn('id', $ids)->get() as $s) {
            if ((int) $s->courier_id === $c->id) {
                continue;
            }
            if (! in_array($s->status, ['CONFIRMED', 'SEARCHING'], true)) {
                $skipped[] = $s->reference;

                continue;
            }
            Dispatch::assign($s, $c, $r->user(), (int) $s->version);
            $assigned++;
        }
        $tour->update(['courier_id' => $c->id, 'status' => 'assigned', 'version' => $tour->version + 1]);
        Tenant::audit($r, 'tour.assigned', 'tour', $tour->reference, after: ['courier' => $c->public_id, 'assigned' => $assigned, 'skipped' => $skipped]);

        return response()->json(['data' => $this->tourRow($tour->fresh()), 'assigned' => $assigned, 'skipped' => $skipped]);
    }
}
