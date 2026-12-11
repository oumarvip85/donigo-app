<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Domain\Dispatch;
use App\Domain\Pricing;
use App\Domain\TenantFinance;
use App\Models\Assignment;
use App\Models\CourierDecision;
use App\Models\CourierDocument;
use App\Models\CourierProfile;
use App\Models\Invitation;
use App\Models\Review;
use App\Models\Role;
use App\Models\ServiceArea;
use App\Models\ServiceLevel;
use App\Models\Shipment;
use App\Models\Tariff;
use App\Models\TariffVersion;
use App\Models\TenantPayoutLine;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Platform;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** D08–D10 flotte et dossiers ; D11–D13 zones, tarifs versionnés et niveaux de service. */
class FleetController extends TenantController
{
    public const DOC_TYPES = ['identity' => 'Pièce d\'identité', 'license' => 'Permis de conduire', 'insurance' => 'Assurance', 'vehicle' => 'Carte grise / véhicule', 'selfie' => 'Photo du visage'];

    private function courier(Request $r, string $id): CourierProfile
    {
        return CourierProfile::where('company_id', $this->cid($r))->where('public_id', $id)->with('user:id,name,email,phone,public_id')->firstOrFail();
    }

    private function requiredDocs(int $cid, ?string $vehicle): array
    {
        $req = Tenant::settings($cid)['courier_requirements'];

        return $req[$vehicle ?? ''] ?? ['identity'];
    }

    private function courierRow(CourierProfile $c, int $stale): array
    {
        $p = Dispatch::lastPosition($c->id);

        return ['id' => $c->public_id, 'name' => $c->user?->name, 'phone' => Platform::mask($c->user?->phone), 'vehicle' => $c->vehicle, 'zone' => $c->zone,
            'status' => $c->status, 'documents_status' => $c->documents_status, 'available' => $c->available,
            'online' => $c->available && $p && $p->recorded_at->gte(now()->subMinutes($stale)), 'missions' => $c->missions_count,
            'rating' => $c->rating_x100 ? round($c->rating_x100 / 100, 2) : null, 'last_seen' => $p?->recorded_at, 'restricted' => (bool) $c->restricted_at,
            'independent' => (bool) $c->independent, 'marketplace' => (bool) $c->marketplace];
    }

    // ---------- D08 ----------
    public function couriers(Request $r)
    {
        $cid = $this->cid($r);
        $stale = (int) Tenant::setting($cid, 'dispatch', 'gps_stale_minutes', 5);
        $q = CourierProfile::where('company_id', $cid)->with('user:id,name,phone')
            ->when($r->q, fn ($q, $s) => $q->whereHas('user', fn ($w) => $w->where('name', 'like', "%$s%")))
            ->when($r->status, fn ($q, $s) => $q->whereIn('status', (array) $s))->when($r->vehicle, fn ($q, $v) => $q->where('vehicle', $v))
            ->when($r->zone, fn ($q, $z) => $q->where('zone', $z))->orderByDesc('id');
        if ($r->query('format') === 'csv') {
            return $this->csv($r, 'livreurs.csv', ['Nom', 'Téléphone (masqué)', 'Véhicule', 'Zone', 'Statut', 'Dossier', 'Missions', 'Note'],
                $q->cursor()->map(fn ($c) => [$c->user?->name, Platform::mask($c->user?->phone), $c->vehicle, $c->zone, $c->status, $c->documents_status, $c->missions_count, $c->rating_x100 ? $c->rating_x100 / 100 : '']), 'couriers.exported');
        }
        $p = $q->paginate(Platform::perPage($r));
        $all = CourierProfile::where('company_id', $cid);
        $online = collect((clone $all)->where('status', 'approved')->get())->filter(fn ($c) => $this->courierRow($c, $stale)['online'])->count();

        return response()->json([
            'kpis' => ['online' => $online, 'offline' => (clone $all)->where('status', 'approved')->count() - $online, 'pending' => (clone $all)->where('status', 'pending')->count(), 'suspended' => (clone $all)->where('status', 'suspended')->count()],
            'zones' => (clone $all)->whereNotNull('zone')->distinct()->pluck('zone'),
            'invitations' => Invitation::where(['scope' => 'courier', 'scope_id' => $cid])->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->latest()->get()->map(fn ($i) => ['email' => Platform::mask($i->email), 'expires_at' => $i->expires_at]),
            'data' => collect($p->items())->map(fn ($c) => $this->courierRow($c, $stale)), 'meta' => $this->meta($p),
        ]);
    }

    public function inviteCourier(Request $r)
    {
        $this->requirePerm($r, 'couriers.invite');
        $d = $r->validate(['email' => 'required|email|max:190', 'name' => 'required|string|max:120']);
        $cid = $this->cid($r);
        $email = mb_strtolower($d['email']);
        $u = User::where('email', $email)->first();
        if ($u && CourierProfile::where('user_id', $u->id)->exists()) {
            throw DomainError::conflict('already_courier', 'Ce compte est déjà livreur.');
        }
        $role = Role::firstOrCreate(['scope' => 'courier', 'scope_id' => $cid, 'key' => 'courier'], ['name' => 'Livreur', 'rank' => 10, 'is_system' => true]);
        $token = Str::random(48);
        $inv = DB::transaction(function () use ($cid, $email, $d, $role, $token, $r) {
            Invitation::where(['scope' => 'courier', 'scope_id' => $cid, 'email' => $email])->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);

            return Invitation::create(['email' => $email, 'name' => $d['name'], 'scope' => 'courier', 'scope_id' => $cid, 'role_id' => $role->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHours(config('donigo.invitation_ttl_hours')), 'invited_by' => $r->user()->id]);
        });
        $link = url('/invitation/'.$token);
        $mailed = TeamController::sendInvite($email, Tenant::company($r)->trade_name, $link, 'livreur');
        Tenant::audit($r, 'courier.invited', 'invitation', $inv->public_id, after: ['email' => $email, 'mailed' => $mailed]);

        return response()->json(['data' => ['mailed' => $mailed, 'link' => $link, 'expires_at' => $inv->expires_at]], 201);
    }

    /** D27 — autoriser un livreur salarié à recevoir les demandes ouvertes (particuliers et commerçants). */
    public function marketplace(Request $r, string $id)
    {
        $this->requirePerm($r, 'couriers.verify');
        $d = $r->validate(['allowed' => 'required|boolean']);
        $c = $this->courier($r, $id);
        if ($d['allowed'] && $c->status !== 'approved') {
            throw DomainError::rule('not_approved', 'Validez d\'abord le dossier du livreur.');
        }
        $before = ['marketplace' => $c->marketplace];
        $c->update(['marketplace' => $d['allowed'], 'marketplace_by' => $r->user()->id, 'marketplace_at' => now()] + ($d['allowed'] ? [] : ['available' => $c->available]));
        if (! $d['allowed']) {
            \App\Models\RequestOffer::where('courier_id', $c->id)->whereIn('status', \App\Domain\Marketplace::OPEN_OFFER)->update(['status' => 'withdrawn']);
        }
        Tenant::audit($r, $d['allowed'] ? 'courier.marketplace_allowed' : 'courier.marketplace_revoked', 'courier', $c->public_id, $before, ['marketplace' => $d['allowed']]);
        if ($c->user) {
            Tenant::notifyUser($c->user, 'courier', $d['allowed'] ? 'Vous pouvez recevoir les demandes ouvertes' : 'Demandes ouvertes désactivées par votre entreprise');
        }

        return $this->courierShow($r, $id);
    }

    // ---------- D09 ----------
    public function courierShow(Request $r, string $id)
    {
        $c = $this->courier($r, $id);
        $cid = $this->cid($r);
        $stale = (int) Tenant::setting($cid, 'dispatch', 'gps_stale_minutes', 5);
        $delivered = Shipment::where('company_id', $cid)->where('courier_id', $c->id)->where('status', 'DELIVERED');
        $withDue = (clone $delivered)->whereNotNull('due_at')->count();
        $onTime = (clone $delivered)->whereNotNull('due_at')->whereColumn('delivered_at', '<=', 'due_at')->count();
        $acc = TenantFinance::activeAccount('courier', $c->id);
        $canPay = $this->can($r, 'payouts.read');

        return response()->json(['data' => $this->courierRow($c, $stale) + [
            'email' => Platform::mask($c->user?->email), 'joined_at' => $c->created_at, 'approved_at' => $c->approved_at,
            'suspended_at' => $c->suspended_at, 'suspension_reason' => $c->suspension_reason, 'independent' => $c->independent, 'marketplace' => $c->marketplace, 'marketplace_at' => $c->marketplace_at,
            'required_documents' => $this->requiredDocs($cid, $c->vehicle), 'doc_types' => self::DOC_TYPES,
            'documents' => CourierDocument::where('courier_id', $c->id)->latest('id')->get()->map(fn ($x) => $this->docRow($x)),
            'decisions' => CourierDecision::where('courier_id', $c->id)->latest('id')->limit(30)->get()->map(fn ($x) => ['decision' => $x->decision, 'reason' => $x->reason, 'actor' => User::whereKey($x->actor_id)->value('name'), 'at' => $x->created_at]),
            'kpis' => ['punctuality' => $withDue ? round(100 * $onTime / $withDue, 1) : null, 'delivered' => (clone $delivered)->count(),
                'reviews' => Review::where('courier_id', $c->id)->where('status', 'visible')->count(),
                'earned_xof' => $canPay ? (int) -1 * (int) DB::table('ledger_postings')->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_postings.account_id')->where('ledger_accounts.code', "courier:{$c->id}:payable")->where('amount', '<', 0)->sum('amount') : null,
                'due_xof' => $canPay ? TenantFinance::courierDue($c->id) : null],
            'payout_account' => $canPay && $acc ? ['method' => $acc->method, 'masked' => $acc->masked, 'verified' => (bool) $acc->verified_at] : null,
            'recent' => Shipment::where('company_id', $cid)->where('courier_id', $c->id)->latest('id')->limit(10)->get()->map(fn ($s) => $this->shipmentRow($s)),
            'payouts' => $canPay ? TenantPayoutLine::where(['beneficiary_type' => 'courier', 'beneficiary_id' => $c->id])->join('tenant_payouts', 'tenant_payouts.id', '=', 'tenant_payout_lines.payout_id')
                ->where('tenant_payouts.company_id', $cid)->orderByDesc('tenant_payouts.id')->limit(10)->get(['tenant_payouts.public_id', 'tenant_payouts.reference', 'tenant_payouts.status', 'tenant_payout_lines.net_xof', 'tenant_payouts.paid_at']) : [],
            'active_missions' => Assignment::where('courier_id', $c->id)->whereNotNull('active_shipment_id')->count(),
        ]]);
    }

    private function docRow(CourierDocument $x): array
    {
        return ['id' => $x->public_id, 'type' => $x->type, 'label' => self::DOC_TYPES[$x->type] ?? $x->type, 'name' => $x->original_name, 'mime' => $x->mime, 'size' => $x->size, 'status' => $x->status, 'note' => $x->note, 'source' => $x->source, 'at' => $x->created_at, 'reviewed_at' => $x->reviewed_at];
    }

    public function suspendCourier(Request $r, string $id)
    {
        $this->requirePerm($r, 'couriers.suspend');
        $d = $r->validate(['action' => 'required|in:suspend,reactivate', 'reason' => 'required|string|min:10|max:2000']);
        $c = $this->courier($r, $id);
        $before = ['status' => $c->status];
        if ($d['action'] === 'suspend') {
            if ($c->status !== 'approved') {
                throw DomainError::conflict('courier_state', 'Seul un livreur actif peut être suspendu.');
            }
            $c->update(['status' => 'suspended', 'available' => false, 'suspended_at' => now(), 'suspension_reason' => $d['reason']]);
        } else {
            if ($c->status !== 'suspended') {
                throw DomainError::conflict('courier_state', 'Ce livreur n\'est pas suspendu.');
            }
            $c->update(['status' => 'approved', 'suspended_at' => null, 'suspension_reason' => null]);
        }
        CourierDecision::create(['courier_id' => $c->id, 'decision' => $d['action'] === 'suspend' ? 'suspended' : 'reactivated', 'reason' => $d['reason'], 'actor_id' => $r->user()->id]);
        if ($c->user) {
            Tenant::notifyUser(User::find($c->user_id), 'courier', $d['action'] === 'suspend' ? 'Compte livreur suspendu' : 'Compte livreur réactivé', null, $d['reason']);
        }
        Tenant::audit($r, 'courier.'.$d['action'], 'courier', $c->public_id, $before, ['status' => $c->status], $d['reason']);

        return response()->json(['data' => ['status' => $c->status]]);
    }

    // ---------- D10 ----------
    public function uploadDocument(Request $r, string $id)
    {
        $this->requirePerm($r, 'couriers.verify');
        $d = $r->validate(['type' => 'required|in:'.implode(',', array_keys(self::DOC_TYPES)), 'file' => 'required|file|mimes:'.implode(',', config('donigo.documents_mimes')).'|max:'.config('donigo.documents_max_kb')]);
        $c = $this->courier($r, $id);
        $f = $r->file('file');
        $path = $f->store('courier-docs/'.$c->id, 'local');
        $doc = CourierDocument::create(['courier_id' => $c->id, 'type' => $d['type'], 'original_name' => mb_substr($f->getClientOriginalName(), 0, 190), 'path' => $path, 'mime' => $f->getMimeType(), 'size' => $f->getSize(),
            'sha256' => hash_file('sha256', Storage::disk('local')->path($path)), 'status' => 'pending', 'source' => 'staff', 'uploaded_by' => $r->user()->id]);
        $c->update(['documents_status' => 'pending']);
        Tenant::audit($r, 'courier.document_added', 'courier', $c->public_id, after: ['type' => $d['type'], 'source' => 'staff']);

        return response()->json(['data' => $this->docRow($doc)], 201);
    }

    public function downloadDocument(Request $r, string $id, string $doc)
    {
        $this->requirePerm($r, 'couriers.verify');
        $c = $this->courier($r, $id);
        $x = CourierDocument::where('courier_id', $c->id)->where('public_id', $doc)->firstOrFail();
        Tenant::audit($r, 'courier.document_viewed', 'courier', $c->public_id, after: ['document' => $x->public_id]);

        return Storage::disk('local')->response($x->path, $x->original_name, ['Content-Type' => $x->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function reviewDocument(Request $r, string $id, string $doc)
    {
        $this->requirePerm($r, 'couriers.verify');
        $d = $r->validate(['decision' => 'required|in:approved,correction', 'note' => 'nullable|string|max:1000']);
        $c = $this->courier($r, $id);
        $x = CourierDocument::where('courier_id', $c->id)->where('public_id', $doc)->firstOrFail();
        if ($d['decision'] === 'correction' && mb_strlen(trim($d['note'] ?? '')) < 5) {
            throw DomainError::rule('note_required', 'Précisez la correction demandée.');
        }
        $x->update(['status' => $d['decision'], 'note' => $d['note'] ?? null, 'reviewed_by' => $r->user()->id, 'reviewed_at' => now()]);
        CourierDecision::create(['courier_id' => $c->id, 'decision' => 'document_'.$d['decision'], 'reason' => (self::DOC_TYPES[$x->type] ?? $x->type).(! empty($d['note']) ? ' — '.$d['note'] : ''), 'actor_id' => $r->user()->id]);
        if ($d['decision'] === 'correction') {
            $c->update(['documents_status' => 'correction']);
            if ($c->user_id) {
                Tenant::notifyUser(User::find($c->user_id), 'courier', 'Correction demandée : '.(self::DOC_TYPES[$x->type] ?? $x->type), null, $d['note']);
            }
        }
        Tenant::audit($r, 'courier.document_'.$d['decision'], 'courier', $c->public_id, after: ['document' => $x->public_id], reason: $d['note'] ?? null);

        return response()->json(['data' => $this->docRow($x)]);
    }

    public function decideCourier(Request $r, string $id)
    {
        $this->requirePerm($r, 'couriers.verify');
        $d = $r->validate(['decision' => 'required|in:approve,reject,hold', 'reason' => 'nullable|string|max:2000', 'vehicle' => 'nullable|in:foot,bike,moto,car,van', 'zone' => 'nullable|string|max:80']);
        $c = $this->courier($r, $id);
        if (! in_array($c->status, ['pending', 'rejected'], true)) {
            throw DomainError::conflict('courier_state', 'Dossier déjà traité.');
        }
        if (isset($d['vehicle'])) {
            $c->vehicle = $d['vehicle'];
        }
        if (isset($d['zone'])) {
            $c->zone = $d['zone'];
        }
        if ($d['decision'] !== 'approve' && mb_strlen(trim($d['reason'] ?? '')) < 10) {
            throw DomainError::rule('reason_required', 'Motif obligatoire (10 caractères minimum).');
        }
        if ($d['decision'] === 'approve') {
            if (! $c->vehicle) {
                throw DomainError::rule('vehicle_required', 'Précisez le véhicule du livreur.');
            }
            $docs = CourierDocument::where('courier_id', $c->id)->get();
            $missing = collect($this->requiredDocs($c->company_id, $c->vehicle))->reject(fn ($t) => $docs->where('type', $t)->where('status', 'approved')->isNotEmpty());
            if ($missing->isNotEmpty()) {
                throw DomainError::rule('documents_incomplete', 'Pièces non validées : '.$missing->map(fn ($t) => self::DOC_TYPES[$t])->implode(', ').'.');
            }
            $c->fill(['status' => 'approved', 'documents_status' => 'approved', 'approved_at' => now()]);
            if ($c->independent) { // D27 : un indépendant validé reçoit les demandes ouvertes
                $c->fill(['marketplace' => true, 'marketplace_by' => $r->user()->id, 'marketplace_at' => now()]);
            }
        } elseif ($d['decision'] === 'reject') {
            $c->fill(['status' => 'rejected', 'documents_status' => 'correction', 'available' => false]);
        } else {
            $c->fill(['documents_status' => 'on_hold']);
        }
        $c->save();
        CourierDecision::create(['courier_id' => $c->id, 'decision' => $d['decision'] === 'approve' ? 'approved' : ($d['decision'] === 'reject' ? 'rejected' : 'on_hold'), 'reason' => $d['reason'] ?? null, 'actor_id' => $r->user()->id]);
        if ($c->user_id) {
            Tenant::notifyUser(User::find($c->user_id), 'courier', ['approve' => 'Dossier approuvé : vous pouvez vous déclarer disponible', 'reject' => 'Dossier refusé : corrections nécessaires', 'hold' => 'Dossier mis en attente'][$d['decision']], null, $d['reason'] ?? null);
        }
        Platform::emit('courier.'.$d['decision'], 'courier', $c->public_id, $c->company_id);
        Tenant::audit($r, 'courier.'.$d['decision'], 'courier', $c->public_id, after: ['status' => $c->status], reason: $d['reason'] ?? null);

        return response()->json(['data' => ['status' => $c->status, 'documents_status' => $c->documents_status, 'marketplace' => (bool) $c->marketplace]]);
    }

    // ---------- D11 zones ----------
    public function areas(Request $r)
    {
        $cid = $this->cid($r);
        $levels = ServiceLevel::where('company_id', $cid)->orderBy('delay_minutes')->get();
        $areas = ServiceArea::where('company_id', $cid)->when($r->city, fn ($q, $c) => $q->where('city', $c))->orderBy('city')->orderBy('commune')->get();
        $tariffs = Tariff::where('company_id', $cid)->get();

        return response()->json([
            'cities' => ServiceArea::where('company_id', $cid)->distinct()->pluck('city'),
            'levels' => $levels->map(fn ($l) => ['id' => $l->public_id, 'code' => $l->code, 'name' => $l->name, 'active' => $l->active]),
            'data' => $areas->map(function ($a) use ($tariffs, $levels, $r) {
                $rows = [];
                foreach ($levels as $l) {
                    if ($r->service && $l->public_id !== $r->service) {
                        continue;
                    }
                    $t = $tariffs->first(fn ($t) => $t->area_id === $a->id && $t->service_level_id === $l->id);
                    $v = $t ? Pricing::effectiveVersion($t) : null;
                    $next = $t ? TariffVersion::where('tariff_id', $t->id)->where('effective_at', '>', now())->orderBy('effective_at')->first() : null;
                    $rows[] = ['service' => $l->public_id, 'service_name' => $l->name, 'base_xof' => $v?->base_xof, 'per_km_xof' => $v?->per_km_xof, 'version' => $v?->version, 'next_effective_at' => $next?->effective_at];
                }

                return ['id' => $a->public_id, 'name' => $a->name, 'city' => $a->city, 'commune' => $a->commune, 'active' => $a->active, 'polygon' => $a->polygon, 'version' => $a->version, 'tariffs' => $rows];
            }),
        ]);
    }

    private function validatePolygon(?array $poly): ?array
    {
        if (! $poly) {
            return null;
        }
        if (count($poly) < 3 || count($poly) > 200) {
            throw DomainError::rule('polygon_invalid', 'Polygone : 3 à 200 sommets.');
        }
        $out = [];
        foreach ($poly as $pt) {
            if (! is_array($pt) || count($pt) !== 2 || ! is_numeric($pt[0]) || ! is_numeric($pt[1]) || abs($pt[0]) > 90 || abs($pt[1]) > 180) {
                throw DomainError::rule('polygon_invalid', 'Coordonnées de polygone invalides.');
            }
            $out[] = [round((float) $pt[0], 6), round((float) $pt[1], 6)];
        }
        // aire non nulle (formule du lacet)
        $area = 0;
        for ($i = 0, $n = count($out); $i < $n; $i++) {
            $j = ($i + 1) % $n;
            $area += $out[$i][1] * $out[$j][0] - $out[$j][1] * $out[$i][0];
        }
        if (abs($area) < 1e-10) {
            throw DomainError::rule('polygon_invalid', 'Polygone dégénéré (aire nulle).');
        }

        return $out;
    }

    public function saveArea(Request $r, ?string $id = null)
    {
        $this->requirePerm($r, 'pricing.update');
        $d = $r->validate(['name' => 'required|string|max:120', 'city' => 'required|string|max:80', 'commune' => 'required|string|max:80', 'polygon' => 'nullable|array', 'version' => 'nullable|integer']);
        $cid = $this->cid($r);
        $poly = $this->validatePolygon($d['polygon'] ?? null);
        $dup = ServiceArea::where(['company_id' => $cid, 'city' => $d['city'], 'commune' => $d['commune']])->when($id, fn ($q) => $q->where('public_id', '!=', $id))->exists();
        if ($dup) {
            throw DomainError::conflict('duplicate_area', 'Cette commune est déjà une zone.');
        }
        if ($id) {
            $a = ServiceArea::where('company_id', $cid)->where('public_id', $id)->firstOrFail();
            if (isset($d['version']) && (int) $d['version'] !== (int) $a->version) {
                throw DomainError::conflict('stale_version', 'Zone modifiée entre-temps.');
            }
            $before = $a->only(['name', 'city', 'commune']);
            $a->update(['name' => $d['name'], 'city' => $d['city'], 'commune' => $d['commune'], 'polygon' => $poly, 'version' => $a->version + 1]);
        } else {
            $before = null;
            $a = ServiceArea::create(['company_id' => $cid, 'name' => $d['name'], 'city' => $d['city'], 'commune' => $d['commune'], 'polygon' => $poly, 'active' => true]);
        }
        Platform::emit('area.changed', 'area', $a->public_id, $cid);
        Tenant::audit($r, $id ? 'area.updated' : 'area.created', 'area', $a->public_id, $before, $a->only(['name', 'city', 'commune', 'version']));

        return response()->json(['data' => ['id' => $a->public_id, 'version' => $a->version]], $id ? 200 : 201);
    }

    public function toggleArea(Request $r, string $id)
    {
        $this->requirePerm($r, 'pricing.update');
        $d = $r->validate(['active' => 'required|boolean', 'confirm' => 'accepted']);
        $a = ServiceArea::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        $a->update(['active' => $d['active'], 'version' => $a->version + 1]);
        Platform::emit('area.changed', 'area', $a->public_id, $a->company_id, ['active' => $a->active]);
        Tenant::audit($r, $a->active ? 'area.activated' : 'area.deactivated', 'area', $a->public_id);

        return response()->json(['data' => ['active' => $a->active]]);
    }

    // ---------- D12 tarifs ----------
    public function tariff(Request $r)
    {
        $cid = $this->cid($r);
        $a = ServiceArea::where('company_id', $cid)->where('public_id', $r->query('area'))->firstOrFail();
        $l = ServiceLevel::where('company_id', $cid)->where('public_id', $r->query('service'))->firstOrFail();
        $t = Tariff::where(['area_id' => $a->id, 'service_level_id' => $l->id])->first();
        $versions = $t ? TariffVersion::where('tariff_id', $t->id)->orderByDesc('version')->get() : collect();
        $eff = $t ? Pricing::effectiveVersion($t) : null;

        return response()->json(['area' => ['id' => $a->public_id, 'name' => $a->name], 'service' => ['id' => $l->public_id, 'name' => $l->name, 'code' => $l->code],
            'effective' => $eff, 'versions' => $versions->map(fn ($v) => $v->only(['version', 'base_xof', 'per_km_xof', 'included_km', 'weight_threshold_g', 'per_kg_xof', 'urgency_xof', 'minimum_xof', 'effective_at', 'note', 'created_at']) + ['by' => User::whereKey($v->created_by)->value('name'), 'effective' => $eff?->id === $v->id]),
            'maps_configured' => Pricing::mapsAvailable(), 'templates' => \App\Models\ParcelTemplate::where('active', true)->orderBy('sort')->get(['code', 'name', 'max_weight_g', 'surcharge_xof'])]);
    }

    private function tariffRules(): array
    {
        return ['base_xof' => 'required|integer|min:0|max:100000000', 'per_km_xof' => 'required|integer|min:0|max:10000000', 'included_km' => 'required|integer|min:0|max:1000',
            'weight_threshold_g' => 'required|integer|min:0|max:1000000', 'per_kg_xof' => 'required|integer|min:0|max:10000000', 'urgency_xof' => 'required|integer|min:0|max:10000000',
            'minimum_xof' => 'required|integer|min:0|max:100000000'];
    }

    /** Calcul serveur sur une entrée de test explicitement marquée ; rien n'est enregistré. */
    public function simulate(Request $r)
    {
        $d = $r->validate($this->tariffRules() + ['service' => 'required|string', 'test_distance_km' => 'nullable|numeric|min:0|max:500', 'test_weight_g' => 'nullable|integer|min:0|max:1000000', 'test_template' => 'nullable|string|max:30']);
        $l = ServiceLevel::where('company_id', $this->cid($r))->where('public_id', $d['service'])->firstOrFail();
        $v = new TariffVersion(array_intersect_key($d, $this->tariffRules()) + ['version' => 0]);
        $b = Pricing::compute($v, $l, ['distance_m' => isset($d['test_distance_km']) ? (int) round($d['test_distance_km'] * 1000) : null, 'distance_is_test' => true, 'weight_g' => $d['test_weight_g'] ?? null, 'template_code' => $d['test_template'] ?? null]);

        return response()->json(['data' => $b + ['test' => true]]);
    }

    /** Publie une nouvelle version datée ; les devis confirmés gardent leur version. */
    public function publishTariff(Request $r)
    {
        $this->requirePerm($r, 'pricing.update');
        $d = $r->validate($this->tariffRules() + ['area' => 'required|string', 'service' => 'required|string', 'effective_at' => 'required|date|after_or_equal:'.now()->subMinutes(5)->toIso8601String(), 'note' => 'nullable|string|max:500', 'confirm' => 'accepted']);
        $cid = $this->cid($r);
        $a = ServiceArea::where('company_id', $cid)->where('public_id', $d['area'])->firstOrFail();
        $l = ServiceLevel::where('company_id', $cid)->where('public_id', $d['service'])->firstOrFail();
        $v = DB::transaction(function () use ($cid, $a, $l, $d, $r) {
            $t = Tariff::firstOrCreate(['area_id' => $a->id, 'service_level_id' => $l->id], ['company_id' => $cid]);
            $t = Tariff::whereKey($t->id)->lockForUpdate()->first();
            $next = (int) TariffVersion::where('tariff_id', $t->id)->max('version') + 1;

            return TariffVersion::create(array_intersect_key($d, $this->tariffRules()) + ['tariff_id' => $t->id, 'version' => $next, 'effective_at' => \Carbon\Carbon::parse($d['effective_at']), 'note' => $d['note'] ?? null, 'created_by' => $r->user()->id, 'created_at' => now()]);
        });
        Platform::emit('tariff.published', 'tariff', $a->public_id.':'.$l->public_id, $cid, ['version' => $v->version]);
        Tenant::audit($r, 'tariff.published', 'tariff', $a->name.' / '.$l->name, after: $v->only(array_keys($this->tariffRules())) + ['version' => $v->version, 'effective_at' => $v->effective_at->toIso8601String()]);

        return response()->json(['data' => ['version' => $v->version, 'effective_at' => $v->effective_at]], 201);
    }

    // ---------- D13 services ----------
    public function services(Request $r)
    {
        $cid = $this->cid($r);
        $areas = ServiceArea::where('company_id', $cid)->get(['id', 'public_id', 'name']);

        return response()->json(['areas' => $areas->map(fn ($a) => ['id' => $a->public_id, 'name' => $a->name]),
            'data' => ServiceLevel::where('company_id', $cid)->orderBy('delay_minutes')->get()->map(function ($l) use ($areas) {
                $ref = TariffVersion::whereIn('tariff_id', Tariff::where('service_level_id', $l->id)->select('id'))->where('effective_at', '<=', now())->min('base_xof');

                return ['id' => $l->public_id, 'code' => $l->code, 'name' => $l->name, 'delay_minutes' => $l->delay_minutes, 'window_start' => $l->window_start, 'window_end' => $l->window_end,
                    'max_weight_g' => $l->max_weight_g, 'daily_capacity' => $l->daily_capacity, 'active' => $l->active, 'version' => $l->version, 'reference_price_xof' => $ref,
                    'areas' => $areas->whereIn('id', $l->area_ids ?? [])->pluck('public_id')->values(), 'all_areas' => empty($l->area_ids)];
            })]);
    }

    public function saveService(Request $r, ?string $id = null)
    {
        $this->requirePerm($r, 'pricing.update');
        $d = $r->validate(['code' => ($id ? 'nullable' : 'required').'|in:planned,standard,express', 'name' => 'required|string|max:80', 'delay_minutes' => 'required|integer|min:5|max:20160',
            'window_start' => 'nullable|date_format:H:i', 'window_end' => 'nullable|date_format:H:i|after:window_start', 'max_weight_g' => 'nullable|integer|min:1|max:1000000',
            'daily_capacity' => 'nullable|integer|min:1|max:100000', 'areas' => 'nullable|array', 'areas.*' => 'string', 'version' => 'nullable|integer']);
        $cid = $this->cid($r);
        $areaIds = ! empty($d['areas']) ? ServiceArea::where('company_id', $cid)->whereIn('public_id', $d['areas'])->pluck('id')->all() : null;
        $vals = ['name' => $d['name'], 'delay_minutes' => $d['delay_minutes'], 'window_start' => $d['window_start'] ?? null, 'window_end' => $d['window_end'] ?? null, 'max_weight_g' => $d['max_weight_g'] ?? null, 'daily_capacity' => $d['daily_capacity'] ?? null, 'area_ids' => $areaIds];
        if ($id) {
            $l = ServiceLevel::where('company_id', $cid)->where('public_id', $id)->firstOrFail();
            if (isset($d['version']) && (int) $d['version'] !== (int) $l->version) {
                throw DomainError::conflict('stale_version', 'Service modifié entre-temps.');
            }
            $before = $l->only(array_keys($vals));
            $l->update($vals + ['version' => $l->version + 1]);
        } else {
            if (ServiceLevel::where(['company_id' => $cid, 'code' => $d['code']])->exists()) {
                throw DomainError::conflict('duplicate_service', 'Ce niveau de service existe déjà.');
            }
            $before = null;
            $l = ServiceLevel::create($vals + ['company_id' => $cid, 'code' => $d['code'], 'active' => true]);
        }
        Platform::emit('service.changed', 'service', $l->public_id, $cid);
        Tenant::audit($r, $id ? 'service.updated' : 'service.created', 'service', $l->public_id, $before, $l->only(array_keys($vals)));

        return response()->json(['data' => ['id' => $l->public_id, 'version' => $l->version]], $id ? 200 : 201);
    }

    public function toggleService(Request $r, string $id)
    {
        $this->requirePerm($r, 'pricing.update');
        $d = $r->validate(['active' => 'required|boolean', 'confirm' => 'accepted']);
        $l = ServiceLevel::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        $l->update(['active' => $d['active'], 'version' => $l->version + 1]);
        Platform::emit('service.changed', 'service', $l->public_id, $l->company_id, ['active' => $l->active]);
        Tenant::audit($r, $l->active ? 'service.activated' : 'service.deactivated', 'service', $l->public_id);

        return response()->json(['data' => ['active' => $l->active]]);
    }
}
