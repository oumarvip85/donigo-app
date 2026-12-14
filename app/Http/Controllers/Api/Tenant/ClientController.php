<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Domain\MerchantBilling;
use App\Domain\TenantFinance;
use App\Models\Claim;
use App\Models\ClaimEvent;
use App\Models\CourierProfile;
use App\Models\CustomerProfile;
use App\Models\DeliveryRequest;
use App\Models\Dispute;
use App\Models\DisputeEvent;
use App\Models\InboxNotification;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\MerchantDocument;
use App\Models\MerchantInvoice;
use App\Models\MerchantOrganization;
use App\Models\MerchantRelation;
use App\Models\MerchantTerms;
use App\Models\Refund;
use App\Models\RelationEvent;
use App\Models\Review;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\ShipperRestriction;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Ledger;
use App\Support\Merchant;
use App\Support\PdfDoc;
use App\Support\Platform;
use App\Support\Rbac;
use App\Support\Tenant;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** D18/D19/D34 commerçants, D20 expéditeurs, D14/D15 réclamations, D31 avis, D24 assistance. */
class ClientController extends TenantController
{
    public const CLAIM_REASONS = ['damaged' => 'Colis endommagé', 'lost' => 'Colis perdu', 'late' => 'Retard', 'missing_item' => 'Article manquant', 'wrong_delivery' => 'Erreur de remise', 'other' => 'Autre'];

    // ---------- D18 ----------
    private function relation(Request $r, string $id): MerchantRelation
    {
        return MerchantRelation::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
    }

    private function merchantStats(int $cid, int $mid): array
    {
        $q = Shipment::where(['company_id' => $cid, 'owner_type' => 'merchant', 'owner_id' => $mid]);

        return ['shipments' => (clone $q)->count(), 'spent_xof' => (int) (clone $q)->whereNotIn('status', ['CANCELLED'])->sum('price_xof'), 'last_at' => (clone $q)->max('created_at')];
    }

    public function merchants(Request $r)
    {
        $cid = $this->cid($r);
        $q = MerchantRelation::where('merchant_relations.company_id', $cid)->join('merchant_organizations as m', 'm.id', '=', 'merchant_relations.merchant_id')
            ->when($r->q, fn ($q, $s) => $q->where('m.name', 'like', "%$s%"))->when($r->status, fn ($q, $s) => $q->whereIn('merchant_relations.status', (array) $s))
            ->when($r->activity, fn ($q, $a) => $q->where('m.activity', $a))
            ->select('merchant_relations.*', 'm.name', 'm.activity', 'm.contact_name', 'm.contact_email', 'm.city')->orderByDesc('merchant_relations.id');
        $map = function ($x) use ($cid) {
            $t = $x->current_terms_version ? MerchantTerms::where(['relation_id' => $x->id, 'version' => $x->current_terms_version])->first() : null;

            return ['id' => $x->public_id, 'name' => $x->name, 'activity' => $x->activity, 'city' => $x->city, 'contact' => $x->contact_name, 'email' => Platform::mask($x->contact_email), 'status' => $x->status,
                'billing_mode' => $t?->billing_mode, 'cod_enabled' => (bool) $t?->cod_enabled] + $this->merchantStats($cid, $x->merchant_id);
        };
        if ($r->query('format') === 'csv') {
            return $this->csv($r, 'commercants.csv', ['Entreprise', 'Secteur', 'Contact', 'Envois', 'Dépenses XOF', 'Facturation', 'Statut'],
                $q->cursor()->map(function ($x) use ($map) {
                    $m = $map($x);

                    return [$m['name'], $m['activity'], $m['contact'], $m['shipments'], $m['spent_xof'], $m['billing_mode'], $m['status']];
                }), 'merchants.exported');
        }
        $p = $q->paginate(Platform::perPage($r));
        $all = MerchantRelation::where('company_id', $cid);

        return response()->json(['kpis' => ['active' => (clone $all)->where('status', 'approved')->count(), 'pending' => (clone $all)->whereIn('status', ['pending', 'draft', 'needs_info'])->count(), 'suspended' => (clone $all)->where('status', 'suspended')->count()],
            'activities' => MerchantOrganization::whereIn('id', MerchantRelation::where('company_id', $cid)->select('merchant_id'))->whereNotNull('activity')->distinct()->pluck('activity'),
            'data' => collect($p->items())->map($map), 'meta' => $this->meta($p)]);
    }

    private function termsRow(?MerchantTerms $t): ?array
    {
        return $t ? $t->only(['version', 'billing_mode', 'credit_limit_xof', 'services', 'cod_enabled', 'cod_limit_xof', 'cod_fee_bps', 'payout_frequency', 'required_documents', 'status', 'approved_at', 'contract_name', 'created_at'])
            + ['has_contract' => (bool) $t->contract_path, 'by' => User::whereKey($t->created_by)->value('name'), 'approved_by' => User::whereKey($t->approved_by)->value('name')] : null;
    }

    /** D19 / D34 — fiche commerçant et conditions versionnées. */
    public function merchant(Request $r, string $id)
    {
        $rel = $this->relation($r, $id);
        $m = MerchantOrganization::findOrFail($rel->merchant_id);
        $cid = $this->cid($r);
        $terms = MerchantTerms::where('relation_id', $rel->id)->orderByDesc('version')->get();
        $acc = TenantFinance::activeAccount('merchant', $m->id);
        $ev = RelationEvent::where('relation_id', $rel->id)->latest('id')->limit(50)->get();
        $names = User::whereIn('id', $ev->pluck('actor_id')->filter())->pluck('name', 'id');

        return response()->json(['data' => [
            'id' => $rel->public_id, 'status' => $rel->status, 'source' => $rel->source, 'decision_reason' => $rel->decision_reason, 'approved_at' => $rel->approved_at, 'suspended_at' => $rel->suspended_at,
            'merchant' => ['id' => $m->public_id, 'name' => $m->name, 'activity' => $m->activity, 'city' => $m->city, 'address' => $m->address, 'contact_name' => $m->contact_name,
                'contact_email' => $m->contact_email, 'contact_phone' => $m->contact_phone, 'registration_number' => $m->registration_number, 'status' => $m->status],
            'current_terms' => $this->termsRow($terms->firstWhere('version', $rel->current_terms_version)),
            'draft_terms' => $this->termsRow($terms->first(fn ($t) => $t->status === 'draft')),
            'terms_history' => $terms->map(fn ($t) => $this->termsRow($t)),
            'stats' => $this->merchantStats($cid, $m->id),
            'shipments' => Shipment::where(['company_id' => $cid, 'owner_type' => 'merchant', 'owner_id' => $m->id])->latest('id')->limit(20)->get()->map(fn ($s) => $this->shipmentRow($s)),
            'members' => Membership::where(['scope' => 'merchant', 'scope_id' => $m->id, 'status' => 'active'])->with(['user:id,name,email', 'role:id,name'])->get()->map(fn ($x) => ['name' => $x->user?->name, 'email' => Platform::mask($x->user?->email), 'role' => $x->role?->name]),
            'invitations' => Invitation::where(['scope' => 'merchant', 'scope_id' => $m->id])->whereNull('accepted_at')->whereNull('revoked_at')->get()->map(fn ($i) => ['email' => Platform::mask($i->email), 'expires_at' => $i->expires_at]),
            'cod' => $this->can($r, 'cod.read') ? ['available_xof' => -1 * Ledger::balance(TenantFinance::codAvailable($cid, $m->id)), 'pending_xof' => -1 * Ledger::balance(TenantFinance::codPending($cid, $m->id))] : null,
            'payout_account' => $acc ? ['id' => $acc->id, 'method' => $acc->method, 'masked' => $acc->masked, 'verified' => (bool) $acc->verified_at] : null,
            'history' => $ev->map(fn ($e) => ['type' => $e->type, 'body' => $e->body, 'actor' => $names[$e->actor_id] ?? 'Commerçant', 'at' => $e->created_at]),
            'documents' => MerchantDocument::where('merchant_id', $m->id)->latest('id')->get()->map(fn ($x) => ['id' => $x->public_id, 'type' => $x->type, 'name' => $x->original_name, 'size' => $x->size, 'created_at' => $x->created_at]),
            'submitted_at' => $m->submitted_at,
            'invoices' => $this->can($r, 'payouts.read') ? MerchantInvoice::where(['company_id' => $cid, 'merchant_id' => $m->id])->latest('id')->limit(24)->get()
                ->map(fn ($i) => ['id' => $i->public_id, 'number' => $i->number, 'period' => $i->period_start->toDateString().' → '.$i->period_end->toDateString(), 'amount_xof' => (int) $i->amount_xof,
                    'status' => $i->status, 'due_on' => $i->due_on?->toDateString(), 'overdue' => $i->status === 'issued' && $i->due_on?->isPast(), 'paid_at' => $i->paid_at, 'payment_reference' => $i->payment_reference]) : null,
        ]]);
    }

    /** Pièce justificative du dossier commerçant (lecture seule, privée). */
    public function merchantDocument(Request $r, string $id, string $doc)
    {
        $rel = $this->relation($r, $id);
        $d = MerchantDocument::where(['merchant_id' => $rel->merchant_id, 'public_id' => $doc])->firstOrFail();
        Tenant::audit($r, 'merchant.document_viewed', 'merchant_document', $d->public_id);

        return Storage::disk('local')->download($d->path, $d->original_name, ['Cache-Control' => 'private, no-store']);
    }

    private function merchantInvoice(Request $r, string $id, string $inv): MerchantInvoice
    {
        $rel = $this->relation($r, $id);

        return MerchantInvoice::where(['company_id' => $this->cid($r), 'merchant_id' => $rel->merchant_id, 'public_id' => $inv])->firstOrFail();
    }

    public function merchantInvoicePdf(Request $r, string $id, string $inv)
    {
        $i = $this->merchantInvoice($r, $id, $inv);

        return PdfDoc::download('pdf.merchant-invoice', ['i' => $i, 'receipt' => false], $i->number.'.pdf');
    }

    /** Règlement reçu hors ligne (virement, espèces) : référence unique et preuve obligatoires. */
    public function recordInvoicePayment(Request $r, string $id, string $inv)
    {
        $this->requirePerm($r, 'payouts.confirm');
        $d = $r->validate(['reference' => 'required|string|max:80', 'proof' => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120', 'confirm' => 'accepted']);
        $i = MerchantBilling::recordPayment($this->merchantInvoice($r, $id, $inv), $r->user(), trim($d['reference']), $d['proof']);
        Tenant::audit($r, 'invoice.paid', 'merchant_invoice', $i->number, after: ['amount_xof' => (int) $i->amount_xof, 'reference' => $i->payment_reference]);

        return response()->json(['data' => ['id' => $i->public_id, 'status' => $i->status, 'paid_at' => $i->paid_at]]);
    }

    private function termsRules(): array
    {
        return ['billing_mode' => 'required|in:prepaid,invoice', 'credit_limit_xof' => 'required|integer|min:0|max:1000000000', 'services' => 'nullable|array', 'services.*' => 'in:planned,standard,express',
            'cod_enabled' => 'required|boolean', 'cod_limit_xof' => 'required|integer|min:0|max:1000000000', 'cod_fee_bps' => 'required|integer|min:0|max:5000',
            'payout_frequency' => 'nullable|in:weekly,biweekly,monthly', 'required_documents' => 'nullable|array', 'required_documents.*' => 'string|max:80'];
    }

    public function saveMerchant(Request $r, ?string $id = null)
    {
        $this->requirePerm($r, 'merchants.manage');
        $d = $r->validate(['name' => 'required|string|max:160', 'activity' => 'nullable|string|max:120', 'city' => 'required|string|max:80', 'address' => 'nullable|string|max:255',
            'contact_name' => 'required|string|max:120', 'contact_email' => 'required|email|max:190', 'contact_phone' => ['required', 'regex:/^\+225\d{10}$/'], 'registration_number' => 'nullable|string|max:80'] + $this->termsRules(),
            ['contact_phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.']);
        if (! $d['cod_enabled']) {
            $d['cod_limit_xof'] = 0;
            $d['cod_fee_bps'] = 0;
        }
        if ($d['billing_mode'] === 'prepaid') {
            $d['credit_limit_xof'] = 0;
        }
        $cid = $this->cid($r);
        $profile = array_intersect_key($d, array_flip(['name', 'activity', 'city', 'address', 'contact_name', 'contact_email', 'contact_phone', 'registration_number']));
        $termVals = array_intersect_key($d, $this->termsRules());
        $rel = DB::transaction(function () use ($id, $r, $cid, $profile, $termVals) {
            if ($id) {
                $rel = MerchantRelation::where('company_id', $cid)->where('public_id', $id)->lockForUpdate()->firstOrFail();
                MerchantOrganization::whereKey($rel->merchant_id)->update($profile);
            } else {
                $m = MerchantOrganization::create($profile + ['status' => 'pending']);
                $rel = MerchantRelation::create(['company_id' => $cid, 'merchant_id' => $m->id, 'status' => 'draft', 'source' => 'tenant']);
            }
            $draft = MerchantTerms::where(['relation_id' => $rel->id, 'status' => 'draft'])->first();
            $current = $rel->current_terms_version ? MerchantTerms::where(['relation_id' => $rel->id, 'version' => $rel->current_terms_version])->first() : null;
            $same = $current && collect($termVals)->every(fn ($v, $k) => $current->{$k} == $v);
            if ($draft) {
                $draft->update($termVals);
            } elseif (! $same) {
                MerchantTerms::create($termVals + ['relation_id' => $rel->id, 'version' => (int) MerchantTerms::where('relation_id', $rel->id)->max('version') + 1, 'status' => 'draft', 'created_by' => $r->user()->id]);
            }
            RelationEvent::create(['relation_id' => $rel->id, 'type' => $id ? 'updated' : 'created', 'body' => $same ? 'Profil mis à jour' : 'Conditions enregistrées (brouillon)', 'actor_id' => $r->user()->id]);

            return $rel;
        });
        Tenant::audit($r, $id ? 'merchant.updated' : 'merchant.created', 'merchant', $rel->public_id, after: ['terms' => $termVals]);

        return response()->json(['data' => ['id' => $rel->public_id]], $id ? 200 : 201);
    }

    public function submitMerchant(Request $r, string $id)
    {
        $this->requirePerm($r, 'merchants.manage');
        $rel = $this->relation($r, $id);
        if (! in_array($rel->status, ['draft', 'needs_info', 'approved'], true) || ! MerchantTerms::where(['relation_id' => $rel->id, 'status' => 'draft'])->exists()) {
            throw DomainError::conflict('relation_state', 'Aucune condition en brouillon à soumettre.');
        }
        if ($rel->status !== 'approved') {
            $rel->update(['status' => 'pending']);
        }
        RelationEvent::create(['relation_id' => $rel->id, 'type' => 'submitted', 'body' => 'Soumis pour approbation', 'actor_id' => $r->user()->id]);
        Tenant::notify($rel->company_id, 'merchants.approve', 'merchant', 'Conditions commerçant à approuver', '/pro/commercants/'.$rel->public_id, 'rel-sub:'.$rel->id.':'.now()->timestamp);
        Tenant::audit($r, 'merchant.submitted', 'merchant', $rel->public_id);

        return response()->json(['data' => ['status' => $rel->status]]);
    }

    /** Approbation explicite : aucune activation implicite du crédit ou du COD. */
    public function decideMerchant(Request $r, string $id)
    {
        $this->requirePerm($r, 'merchants.approve');
        $d = $r->validate(['decision' => 'required|in:approve,needs_info,reject,suspend,reactivate', 'reason' => 'nullable|string|max:2000']);
        if ($d['decision'] !== 'approve' && mb_strlen(trim($d['reason'] ?? '')) < 10) {
            throw DomainError::rule('reason_required', 'Motif obligatoire (10 caractères minimum).');
        }
        $rel = DB::transaction(function () use ($r, $id, $d) {
            $rel = MerchantRelation::where('company_id', $this->cid($r))->where('public_id', $id)->lockForUpdate()->firstOrFail();
            $draft = MerchantTerms::where(['relation_id' => $rel->id, 'status' => 'draft'])->first();
            switch ($d['decision']) {
                case 'approve':
                    if (! $draft) {
                        throw DomainError::conflict('nothing_to_approve', 'Aucune condition en attente d\'approbation.');
                    }
                    if (in_array($rel->status, ['rejected', 'suspended'], true)) {
                        throw DomainError::conflict('relation_state', 'Relation refusée ou suspendue.');
                    }
                    MerchantTerms::where(['relation_id' => $rel->id, 'status' => 'approved'])->update(['status' => 'superseded']);
                    $draft->update(['status' => 'approved', 'approved_by' => $r->user()->id, 'approved_at' => now()]);
                    $rel->update(['status' => 'approved', 'current_terms_version' => $draft->version, 'approved_at' => $rel->approved_at ?? now(), 'decision_reason' => $d['reason'] ?? null]);
                    MerchantOrganization::whereKey($rel->merchant_id)->where('status', 'pending')->update(['status' => 'active']);
                    break;
                case 'needs_info':
                    if (! in_array($rel->status, ['draft', 'pending'], true)) {
                        throw DomainError::conflict('relation_state', 'Demande de correction impossible dans cet état.');
                    }
                    $rel->update(['status' => 'needs_info', 'decision_reason' => $d['reason']]);
                    break;
                case 'reject':
                    if (! in_array($rel->status, ['draft', 'pending', 'needs_info'], true)) {
                        throw DomainError::conflict('relation_state', 'Refus impossible dans cet état.');
                    }
                    $rel->update(['status' => 'rejected', 'decision_reason' => $d['reason']]);
                    break;
                case 'suspend':
                    if ($rel->status !== 'approved') {
                        throw DomainError::conflict('relation_state', 'Seule une relation active peut être suspendue.');
                    }
                    $rel->update(['status' => 'suspended', 'suspended_at' => now(), 'decision_reason' => $d['reason']]);
                    break;
                case 'reactivate':
                    if ($rel->status !== 'suspended') {
                        throw DomainError::conflict('relation_state', 'Relation non suspendue.');
                    }
                    $rel->update(['status' => 'approved', 'suspended_at' => null, 'decision_reason' => $d['reason']]);
            }
            RelationEvent::create(['relation_id' => $rel->id, 'type' => $d['decision'], 'body' => $d['reason'] ?? null, 'actor_id' => $r->user()->id]);

            return $rel;
        });
        foreach (Membership::where(['scope' => 'merchant', 'scope_id' => $rel->merchant_id, 'status' => 'active'])->with('user')->get() as $m) {
            Tenant::notifyUser($m->user, 'merchant', 'Décision du transporteur '.Tenant::company($r)->trade_name.' : '.['approve' => 'approuvé', 'needs_info' => 'correction demandée', 'reject' => 'refusé', 'suspend' => 'suspendu', 'reactivate' => 'réactivé'][$d['decision']], null, $d['reason'] ?? null);
        }
        Platform::emit('merchant_relation.'.$d['decision'], 'merchant_relation', $rel->public_id, $rel->company_id);
        $labels = ['approve' => 'approuvée', 'needs_info' => 'à compléter', 'reject' => 'refusée', 'suspend' => 'suspendue', 'reactivate' => 'réactivée'];
        Merchant::notify((int) $rel->merchant_id, 'dashboard.read', 'relation', 'Votre relation avec '.Tenant::company($r)->trade_name.' est '.($labels[$d['decision']] ?? $d['decision']), '/compte', 'rel-dec:'.$rel->id.':'.now()->timestamp, $d['reason'] ?? null);
        Tenant::audit($r, 'merchant.'.$d['decision'], 'merchant', $rel->public_id, after: ['status' => $rel->status, 'terms_version' => $rel->current_terms_version], reason: $d['reason'] ?? null);

        return response()->json(['data' => ['status' => $rel->status, 'terms_version' => $rel->current_terms_version]]);
    }

    public function uploadContract(Request $r, string $id)
    {
        $this->requirePerm($r, 'merchants.manage');
        $r->validate(['file' => 'required|file|mimes:pdf|max:'.config('donigo.documents_max_kb')]);
        $rel = $this->relation($r, $id);
        $draft = MerchantTerms::where(['relation_id' => $rel->id, 'status' => 'draft'])->first();
        if (! $draft) {
            $cur = MerchantTerms::where(['relation_id' => $rel->id, 'version' => $rel->current_terms_version])->firstOrFail();
            $draft = $cur->replicate(['status', 'approved_by', 'approved_at', 'contract_path', 'contract_name']);
            $draft->fill(['version' => (int) MerchantTerms::where('relation_id', $rel->id)->max('version') + 1, 'status' => 'draft', 'created_by' => $r->user()->id])->save();
        }
        $f = $r->file('file');
        $draft->update(['contract_path' => $f->store('merchant-contracts/'.$rel->company_id, 'local'), 'contract_name' => mb_substr($f->getClientOriginalName(), 0, 190)]);
        RelationEvent::create(['relation_id' => $rel->id, 'type' => 'contract', 'body' => 'Contrat joint à la version '.$draft->version, 'actor_id' => $r->user()->id]);
        Tenant::audit($r, 'merchant.contract_uploaded', 'merchant', $rel->public_id, after: ['version' => $draft->version]);

        return response()->json(['data' => ['version' => $draft->version]], 201);
    }

    public function contract(Request $r, string $id, int $version)
    {
        $this->requirePerm($r, 'merchants.read');
        $rel = $this->relation($r, $id);
        $t = MerchantTerms::where(['relation_id' => $rel->id, 'version' => $version])->whereNotNull('contract_path')->firstOrFail();
        Tenant::audit($r, 'merchant.contract_viewed', 'merchant', $rel->public_id, after: ['version' => $version]);

        return Storage::disk('local')->download($t->contract_path, $t->contract_name ?: 'contrat-v'.$version.'.pdf', ['Cache-Control' => 'private, no-store']);
    }

    public function inviteMerchant(Request $r, string $id)
    {
        $this->requirePerm($r, 'merchants.manage');
        $d = $r->validate(['email' => 'nullable|email|max:190']);
        $rel = $this->relation($r, $id);
        $m = MerchantOrganization::findOrFail($rel->merchant_id);
        if (Membership::where(['scope' => 'merchant', 'scope_id' => $m->id, 'status' => 'active'])->exists()) {
            throw DomainError::conflict('already_member', 'Le commerçant a déjà un responsable actif.');
        }
        $email = mb_strtolower($d['email'] ?? $m->contact_email);
        Rbac::syncMerchant($m->id);
        $role = Role::where(['scope' => 'merchant', 'scope_id' => $m->id, 'key' => 'merchant_owner'])->firstOrFail();
        $token = Str::random(48);
        Invitation::where(['scope' => 'merchant', 'scope_id' => $m->id, 'email' => $email])->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $inv = Invitation::create(['email' => $email, 'name' => $m->contact_name, 'scope' => 'merchant', 'scope_id' => $m->id, 'role_id' => $role->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHours(config('donigo.invitation_ttl_hours')), 'invited_by' => $r->user()->id]);
        $link = url('/invitation/'.$token);
        $mailed = TeamController::sendInvite($email, Tenant::company($r)->trade_name, $link, 'commerçant');
        RelationEvent::create(['relation_id' => $rel->id, 'type' => 'invited', 'body' => 'Invitation envoyée à '.Platform::mask($email), 'actor_id' => $r->user()->id]);
        Tenant::audit($r, 'merchant.invited', 'merchant', $rel->public_id, after: ['mailed' => $mailed]);

        return response()->json(['data' => ['mailed' => $mailed, 'link' => $link, 'expires_at' => $inv->expires_at]], 201);
    }

    public function verifyPayoutAccount(Request $r, string $id)
    {
        $this->requirePerm($r, 'merchants.approve');
        $r->validate(['confirm' => 'accepted']);
        $rel = $this->relation($r, $id);
        if ($rel->status !== 'approved') {
            throw DomainError::conflict('relation_state', 'Relation non approuvée.');
        }
        $acc = TenantFinance::activeAccount('merchant', $rel->merchant_id) ?? throw DomainError::rule('no_account', 'Aucun compte de versement déclaré par le commerçant.');
        $acc->update(['verified_at' => now(), 'verified_by' => $r->user()->id]);
        RelationEvent::create(['relation_id' => $rel->id, 'type' => 'account_verified', 'body' => 'Compte '.$acc->masked.' vérifié', 'actor_id' => $r->user()->id]);
        Tenant::audit($r, 'merchant.payout_account_verified', 'merchant', $rel->public_id, after: ['masked' => $acc->masked]);

        return response()->json(['data' => ['verified' => true]]);
    }

    // ---------- D20 ----------
    public function shippers(Request $r)
    {
        $cid = $this->cid($r);
        $q = Shipment::where(['company_id' => $cid, 'owner_type' => 'customer'])
            ->when($r->commune, fn ($q, $c) => $q->where('origin_commune', $c))
            ->when($r->from, fn ($q, $f) => $q->where('created_at', '>=', $f))->when($r->to, fn ($q, $t) => $q->where('created_at', '<=', Carbon::parse($t)->endOfDay()))
            ->selectRaw('owner_id, count(*) as n, sum(price_xof) as total, max(created_at) as last_at')->groupBy('owner_id');
        $rows = collect($q->get())->map(function ($x) use ($cid) {
            $cp = CustomerProfile::with('user:id,public_id,name,phone')->find($x->owner_id);
            $restricted = ShipperRestriction::where(['company_id' => $cid, 'owner_type' => 'customer', 'owner_id' => $x->owner_id, 'active' => true])->exists();

            return ['id' => $cp?->user?->public_id, 'name' => $cp?->user?->name, 'phone' => Platform::mask($cp?->user?->phone), 'shipments' => (int) $x->n, 'total_xof' => (int) $x->total, 'last_at' => $x->last_at, 'status' => $restricted ? 'restricted' : 'active'];
        })->filter(fn ($x) => $x['id'])
            ->when($r->q, fn ($c, $s) => $c->filter(fn ($x) => str_contains(mb_strtolower($x['name']), mb_strtolower($s))))
            ->when($r->status, fn ($c, $s) => $c->where('status', $s))->sortByDesc('last_at')->values();
        if ($r->query('format') === 'csv') {
            return $this->csv($r, 'expediteurs.csv', ['Nom', 'Téléphone (masqué)', 'Envois', 'Total XOF', 'Dernière activité', 'État'], $rows->map(fn ($x) => [$x['name'], $x['phone'], $x['shipments'], $x['total_xof'], $x['last_at'], $x['status']]), 'shippers.exported');
        }
        $per = Platform::perPage($r);
        $page = max(1, (int) $r->query('page', 1));

        return response()->json(['data' => $rows->slice(($page - 1) * $per, $per)->values(), 'meta' => ['total' => $rows->count(), 'page' => $page, 'last_page' => max(1, (int) ceil($rows->count() / $per))],
            'communes' => Shipment::where(['company_id' => $cid, 'owner_type' => 'customer'])->whereNotNull('origin_commune')->distinct()->pluck('origin_commune')]);
    }

    private function customer(Request $r, string $id): CustomerProfile
    {
        $cp = CustomerProfile::whereHas('user', fn ($w) => $w->where('public_id', $id))->with('user:id,public_id,name,phone')->firstOrFail();
        // Seuls les expéditeurs ayant au moins un envoi avec ce tenant sont visibles.
        abort_unless(Shipment::where(['company_id' => $this->cid($r), 'owner_type' => 'customer', 'owner_id' => $cp->id])->exists(), 404);

        return $cp;
    }

    public function shipper(Request $r, string $id)
    {
        $cp = $this->customer($r, $id);
        $cid = $this->cid($r);
        $ships = Shipment::where(['company_id' => $cid, 'owner_type' => 'customer', 'owner_id' => $cp->id])->latest('id')->limit(30)->get();

        return response()->json(['data' => ['id' => $cp->user->public_id, 'name' => $cp->user->name, 'phone' => Platform::mask($cp->user->phone),
            'addresses' => $ships->pluck('origin_commune')->filter()->countBy()->sortDesc()->keys()->take(5)->values(),
            'restrictions' => ShipperRestriction::where(['company_id' => $cid, 'owner_type' => 'customer', 'owner_id' => $cp->id])->latest('id')->get(['reason', 'active', 'created_at', 'lifted_at']),
            'shipments' => $ships->map(fn ($s) => $this->shipmentRow($s))]]);
    }

    /** Restriction locale au tenant (jamais globale). */
    public function restrictShipper(Request $r, string $id)
    {
        $this->requirePerm($r, 'shippers.restrict');
        $d = $r->validate(['action' => 'required|in:restrict,lift', 'reason' => 'required|string|min:10|max:2000']);
        $cp = $this->customer($r, $id);
        $cid = $this->cid($r);
        $active = ShipperRestriction::where(['company_id' => $cid, 'owner_type' => 'customer', 'owner_id' => $cp->id, 'active' => true])->first();
        if ($d['action'] === 'restrict') {
            if ($active) {
                throw DomainError::conflict('already_restricted', 'Expéditeur déjà restreint.');
            }
            ShipperRestriction::create(['company_id' => $cid, 'owner_type' => 'customer', 'owner_id' => $cp->id, 'reason' => $d['reason'], 'created_by' => $r->user()->id]);
        } else {
            if (! $active) {
                throw DomainError::conflict('not_restricted', 'Aucune restriction active.');
            }
            $active->update(['active' => false, 'lifted_by' => $r->user()->id, 'lifted_at' => now()]);
        }
        Tenant::audit($r, 'shipper.'.$d['action'], 'customer', $cp->user->public_id, reason: $d['reason']);

        return response()->json(['data' => ['status' => $d['action'] === 'restrict' ? 'restricted' : 'active']]);
    }

    // ---------- D14 / D15 ----------
    private function claimRow(Claim $c, $ships, $names): array
    {
        $s = $ships[$c->shipment_id] ?? null;

        return ['id' => $c->public_id, 'reference' => $c->reference, 'reason' => $c->reason, 'reason_label' => self::CLAIM_REASONS[$c->reason] ?? $c->reason, 'status' => $c->status,
            'amount_requested_xof' => (int) $c->amount_requested_xof, 'amount_approved_xof' => $c->amount_approved_xof, 'assignee' => $names[$c->assignee_id] ?? null, 'due_at' => $c->due_at,
            'shipment' => $s?->reference, 'shipment_id' => $s?->public_id, 'owner' => $s ? $this->ownerLabel($s) : null, 'owner_type' => $c->owner_type, 'created_at' => $c->created_at];
    }

    public function claims(Request $r)
    {
        $cid = $this->cid($r);
        $q = Claim::where('company_id', $cid)->when($r->status, fn ($q, $s) => $q->whereIn('status', (array) $s))->when($r->reason, fn ($q, $x) => $q->where('reason', $x))
            ->when($r->q, fn ($q, $s) => $q->where(fn ($w) => $w->where('reference', 'like', "%$s%")->orWhereIn('shipment_id', Shipment::where('company_id', $cid)->where('reference', 'like', "%$s%")->select('id'))))
            ->when($r->min, fn ($q, $m) => $q->where('amount_requested_xof', '>=', (int) $m))
            ->when($r->from, fn ($q, $f) => $q->where('created_at', '>=', $f))->when($r->to, fn ($q, $t) => $q->where('created_at', '<=', Carbon::parse($t)->endOfDay()))->orderByDesc('id');
        $rowsFor = function ($items) {
            $items = collect($items);

            return [Shipment::whereIn('id', $items->pluck('shipment_id'))->get()->keyBy('id'), User::whereIn('id', $items->pluck('assignee_id')->filter())->pluck('name', 'id')];
        };
        if ($r->query('format') === 'csv') {
            $all = $q->get();
            [$ships, $names] = $rowsFor($all);

            return $this->csv($r, 'reclamations.csv', ['Dossier', 'Colis', 'Client', 'Motif', 'Montant demandé', 'Montant approuvé', 'Responsable', 'État', 'Ouvert le'],
                $all->map(function ($c) use ($ships, $names) {
                    $x = $this->claimRow($c, $ships, $names);

                    return [$x['reference'], $x['shipment'], $x['owner'], $x['reason_label'], $x['amount_requested_xof'], $x['amount_approved_xof'], $x['assignee'], $x['status'], $c->created_at->toIso8601String()];
                }), 'claims.exported');
        }
        $p = $q->paginate(Platform::perPage($r));
        [$ships, $names] = $rowsFor($p->items());
        $all = Claim::where('company_id', $cid);

        return response()->json(['kpis' => ['open' => (clone $all)->where('status', 'open')->count(), 'review' => (clone $all)->where('status', 'awaiting_info')->count(), 'approved' => (clone $all)->where('status', 'approved')->count()],
            'reasons' => self::CLAIM_REASONS, 'data' => collect($p->items())->map(fn ($c) => $this->claimRow($c, $ships, $names)), 'meta' => $this->meta($p)]);
    }

    public function claim(Request $r, string $id)
    {
        $c = Claim::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        $s = Shipment::find($c->shipment_id);
        $ev = ClaimEvent::where('claim_id', $c->id)->orderBy('id')->get();
        $names = User::whereIn('id', $ev->pluck('actor_id')->merge([$c->assignee_id, $c->decided_by])->filter())->pluck('name', 'id');

        return response()->json(['data' => $this->claimRow($c, [$s->id => $s], $names) + [
            'description' => $c->description, 'attachments' => collect($c->attachments ?? [])->map(fn ($a, $i) => ['index' => $i, 'name' => $a['name'] ?? 'pièce']),
            'decision_reason' => $c->decision_reason, 'decided_by' => $names[$c->decided_by] ?? null, 'decided_at' => $c->decided_at, 'escalated' => (bool) $c->dispute_id,
            'declared_value_xof' => $s->declared_value_xof, 'paid_xof' => (int) $s->paid_xof, 'refundable_xof' => TenantFinance::refundable($s),
            'shipment_detail' => $this->shipmentRow($s),
            'refunds' => Refund::where('claim_id', $c->id)->get(['public_id', 'reference', 'amount_xof', 'status']),
            'events' => $ev->map(fn ($e) => ['type' => $e->type, 'body' => $e->body, 'visible_to_owner' => $e->visible_to_owner, 'actor' => $names[$e->actor_id] ?? 'Client', 'at' => $e->created_at]),
        ]]);
    }

    public function claimAttachment(Request $r, string $id, int $index)
    {
        $c = Claim::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        $a = ($c->attachments ?? [])[$index] ?? abort(404);
        Tenant::audit($r, 'claim.attachment_viewed', 'claim', $c->reference);

        return Storage::disk('local')->download($a['path'], $a['name'] ?? 'piece', ['Cache-Control' => 'private, no-store']);
    }

    public function claimAction(Request $r, string $id)
    {
        $this->requirePerm($r, 'claims.decide');
        $d = $r->validate(['action' => 'required|in:take,request_info,approve,reject,escalate,note', 'body' => 'nullable|string|max:4000', 'amount_xof' => 'nullable|integer|min:1']);
        $c = DB::transaction(function () use ($r, $id, $d) {
            $c = Claim::where('company_id', $this->cid($r))->where('public_id', $id)->lockForUpdate()->firstOrFail();
            $open = in_array($c->status, ['open', 'awaiting_info'], true);
            $need = fn ($min = 10) => mb_strlen(trim($d['body'] ?? '')) >= $min ?: throw DomainError::rule('reason_required', 'Motif obligatoire ('.$min.' caractères minimum).');
            $visible = true;
            switch ($d['action']) {
                case 'take':
                    $c->update(['assignee_id' => $r->user()->id]);
                    $visible = false;
                    break;
                case 'note':
                    $need(2);
                    $visible = false;
                    break;
                case 'request_info':
                    $open ?: throw DomainError::conflict('claim_closed', 'Réclamation déjà décidée.');
                    $need(10);
                    $c->update(['status' => 'awaiting_info']);
                    break;
                case 'approve':
                    $open ?: throw DomainError::conflict('claim_closed', 'Réclamation déjà décidée.');
                    $need(10);
                    $amt = (int) ($d['amount_xof'] ?? 0);
                    if ($amt < 1 || $amt > $c->amount_requested_xof) {
                        throw DomainError::rule('amount_invalid', 'Montant approuvé entre 1 et le montant demandé.');
                    }
                    $c->update(['status' => 'approved', 'amount_approved_xof' => $amt, 'decision_reason' => $d['body'], 'decided_by' => $r->user()->id, 'decided_at' => now()]);
                    break;
                case 'reject':
                    $open ?: throw DomainError::conflict('claim_closed', 'Réclamation déjà décidée.');
                    $need(10);
                    $c->update(['status' => 'rejected', 'decision_reason' => $d['body'], 'decided_by' => $r->user()->id, 'decided_at' => now()]);
                    break;
                case 'escalate':
                    $open ?: throw DomainError::conflict('claim_closed', 'Réclamation déjà décidée.');
                    $need(10);
                    if ($c->dispute_id) {
                        throw DomainError::conflict('already_escalated', 'Déjà escaladée.');
                    }
                    $s = Shipment::find($c->shipment_id);
                    $disp = Dispute::create(['reference' => Platform::reference('LIT', 'disputes'), 'company_id' => $c->company_id, 'shipment_id' => $c->shipment_id,
                        'parties' => Tenant::company($r)->trade_name.' / '.$this->ownerLabel($s), 'opened_by_role' => 'tenant', 'reason' => $c->reason, 'amount_xof' => $c->amount_requested_xof, 'priority' => 'normal', 'status' => 'open']);
                    DisputeEvent::create(['dispute_id' => $disp->id, 'type' => 'note', 'body' => 'Escalade de la réclamation '.$c->reference.' : '.$d['body'], 'internal' => true, 'actor_id' => $r->user()->id]);
                    $c->update(['status' => 'escalated', 'dispute_id' => $disp->id]);
                    break;
            }
            ClaimEvent::create(['claim_id' => $c->id, 'type' => $d['action'], 'body' => $d['body'] ?? null, 'visible_to_owner' => $visible, 'actor_id' => $r->user()->id]);

            return $c;
        });
        Platform::emit('claim.'.$d['action'], 'claim', $c->public_id, $c->company_id);
        $labels = ['request_info' => 'complément demandé', 'approve' => 'approuvée', 'reject' => 'refusée', 'escalate' => 'transmise à la plateforme'];
        if (isset($labels[$d['action']]) && ($req = DeliveryRequest::where('shipment_id', $c->shipment_id)->with('sender')->first()) && $req->sender) {
            Tenant::notifyUser($req->sender, 'claim', 'Réclamation '.$c->reference.' : '.$labels[$d['action']], 's:/reclamations/'.$c->public_id, $d['body'] ?? null);
        }
        Tenant::audit($r, 'claim.'.$d['action'], 'claim', $c->reference, after: ['status' => $c->status, 'amount' => $c->amount_approved_xof], reason: $d['body'] ?? null);

        return response()->json(['data' => ['status' => $c->status]]);
    }

    // ---------- D31 ----------
    public function reviews(Request $r)
    {
        $cid = $this->cid($r);
        $q = Review::where('company_id', $cid)->when($r->status, fn ($q, $s) => $q->where('status', $s))->when($r->rating, fn ($q, $x) => $q->where('rating', (int) $x))
            ->when($r->courier, fn ($q, $c) => $q->whereIn('courier_id', CourierProfile::where('public_id', $c)->select('id')))->orderByDesc('id');
        $map = function ($v) {
            $c = $v->courier_id ? CourierProfile::with('user:id,name')->find($v->courier_id) : null;

            return ['id' => $v->public_id, 'rating' => $v->rating, 'comment' => $v->status === 'hidden' && ! $this->can(request(), 'reviews.moderate') ? null : $v->comment, 'status' => $v->status, 'hidden_reason' => $v->hidden_reason,
                'courier' => $c?->user?->name, 'courier_id' => $c?->public_id, 'shipment' => Shipment::whereKey($v->shipment_id)->value('reference'), 'shipment_id' => Shipment::whereKey($v->shipment_id)->value('public_id'), 'at' => $v->created_at];
        };
        if ($r->query('format') === 'csv') {
            return $this->csv($r, 'avis.csv', ['Date', 'Livreur', 'Commande', 'Note', 'Statut'], $q->cursor()->map(function ($v) use ($map) {
                $x = $map($v);

                return [$v->created_at->toIso8601String(), $x['courier'], $x['shipment'], $x['rating'], $x['status']];
            }), 'reviews.exported');
        }
        $p = $q->paginate(Platform::perPage($r));
        $vis = Review::where('company_id', $cid)->where('status', 'visible');
        $delivered = Shipment::where('company_id', $cid)->where('status', 'DELIVERED')->count();
        $monthly = Review::where('company_id', $cid)->where('status', 'visible')->where('created_at', '>=', now()->subMonths(5)->startOfMonth())->get(['rating', 'created_at'])
            ->groupBy(fn ($v) => $v->created_at->format('Y-m'))->map(fn ($g) => round($g->avg('rating'), 2));

        return response()->json(['kpis' => ['average' => (clone $vis)->count() ? round((clone $vis)->avg('rating'), 2) : null, 'count' => (clone $vis)->count(),
            'claim_rate' => $delivered ? round(100 * Claim::where('company_id', $cid)->count() / $delivered, 1) : null],
            'histogram' => collect([1, 2, 3, 4, 5])->mapWithKeys(fn ($n) => [$n => (clone $vis)->where('rating', $n)->count()]), 'monthly' => $monthly,
            'data' => collect($p->items())->map($map), 'meta' => $this->meta($p)]);
    }

    public function moderateReview(Request $r, string $id)
    {
        $this->requirePerm($r, 'reviews.moderate');
        $d = $r->validate(['action' => 'required|in:hide,show', 'reason' => 'required|string|min:10|max:1000']);
        $v = Review::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        $v->update($d['action'] === 'hide' ? ['status' => 'hidden', 'hidden_reason' => $d['reason'], 'moderated_by' => $r->user()->id, 'moderated_at' => now()] : ['status' => 'visible', 'hidden_reason' => null, 'moderated_by' => $r->user()->id, 'moderated_at' => now()]);
        if ($v->courier_id) {
            $avg = Review::where(['courier_id' => $v->courier_id, 'status' => 'visible'])->avg('rating');
            CourierProfile::whereKey($v->courier_id)->update(['rating_x100' => $avg ? (int) round($avg * 100) : null]);
        }
        Tenant::audit($r, 'review.'.$d['action'], 'review', $v->public_id, reason: $d['reason']);

        return response()->json(['data' => ['status' => $v->status]]);
    }

    // ---------- D24 ----------
    public function tickets(Request $r)
    {
        $cid = $this->cid($r);
        $q = Ticket::where('company_id', $cid)->when($r->status, fn ($q, $s) => $q->where('status', $s))->when($r->priority, fn ($q, $p) => $q->where('priority', $p))
            ->when($r->q, fn ($q, $s) => $q->where(fn ($w) => $w->where('reference', 'like', "%$s%")->orWhere('subject', 'like', "%$s%")))
            ->when($r->mine, fn ($q) => $q->where('assignee_id', $r->user()->id))->orderByRaw("case status when 'open' then 0 when 'pending' then 1 else 2 end")->orderByDesc('updated_at');
        $p = $q->paginate(Platform::perPage($r));
        $names = User::whereIn('id', collect($p->items())->pluck('assignee_id')->filter())->pluck('name', 'id');

        return response()->json(['data' => collect($p->items())->map(fn ($t) => ['id' => $t->public_id, 'reference' => $t->reference, 'subject' => $t->subject, 'requester' => $t->requester_label, 'requester_role' => $t->requester_role,
            'priority' => $t->priority, 'status' => $t->status, 'assignee' => $names[$t->assignee_id] ?? null, 'unread' => $t->last_reply_at && (! $t->agent_read_at || $t->agent_read_at->lt($t->last_reply_at)), 'updated_at' => $t->updated_at, 'escalated' => (bool) $t->escalated_at]),
            'meta' => $this->meta($p)]);
    }

    private function ticket(Request $r, string $id): Ticket
    {
        return Ticket::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
    }

    public function ticketShow(Request $r, string $id)
    {
        $t = $this->ticket($r, $id);
        $t->update(['agent_read_at' => now()]);
        $msgs = TicketMessage::where('ticket_id', $t->id)->orderBy('id')->get();
        $names = User::whereIn('id', $msgs->pluck('author_id')->merge([$t->assignee_id])->filter())->pluck('name', 'id');
        $s = $t->shipment_id ? Shipment::where('company_id', $this->cid($r))->find($t->shipment_id) : null;

        return response()->json(['data' => ['id' => $t->public_id, 'reference' => $t->reference, 'subject' => $t->subject, 'requester' => $t->requester_label, 'requester_role' => $t->requester_role, 'priority' => $t->priority,
            'status' => $t->status, 'assignee' => $names[$t->assignee_id] ?? null, 'escalated' => (bool) $t->escalated_at, 'shipment' => $s ? $this->shipmentRow($s) : null,
            'members' => Tenant::usersWith($this->cid($r), 'tickets.reply')->map(fn ($u) => ['id' => $u->public_id, 'name' => $u->name])->values(),
            'messages' => $msgs->map(fn ($m) => ['id' => $m->id, 'side' => $m->author_side, 'internal' => $m->internal, 'body' => $m->body, 'author' => $m->author_side === 'agent' ? ($names[$m->author_id] ?? 'Équipe') : ($m->author_side === 'system' ? 'Système' : $t->requester_label),
                'attachments' => collect($m->attachments ?? [])->map(fn ($a, $i) => ['index' => $i, 'name' => $a['name']]), 'at' => $m->created_at])]]);
    }

    public function ticketReply(Request $r, string $id)
    {
        $this->requirePerm($r, 'tickets.reply');
        $d = $r->validate(['body' => 'required|string|max:8000', 'internal' => 'boolean', 'files' => 'array|max:3', 'files.*' => 'file|max:5120|mimes:pdf,jpg,jpeg,png']);
        $t = $this->ticket($r, $id);
        $internal = (bool) ($d['internal'] ?? false);
        if ($t->status === 'resolved' && ! $internal) {
            throw DomainError::conflict('closed', 'Ticket résolu : rouvrez-le avant de répondre.');
        }
        $atts = [];
        foreach ($r->file('files', []) as $f) {
            $atts[] = ['name' => mb_substr($f->getClientOriginalName(), 0, 150), 'path' => $f->storeAs('private/tickets/'.$t->public_id, Str::uuid().'.'.$f->extension(), 'local'), 'mime' => $f->getMimeType()];
        }
        TicketMessage::create(['ticket_id' => $t->id, 'author_id' => $r->user()->id, 'author_side' => 'agent', 'internal' => $internal, 'body' => $d['body'], 'attachments' => $atts ?: null, 'idempotency_key' => $r->header('Idempotency-Key')]);
        if (! $internal) {
            $t->update(['status' => 'pending', 'last_reply_at' => now(), 'agent_read_at' => now()]);
            Platform::emit('ticket.message', 'ticket', $t->public_id, $t->company_id);
            if ($t->requester_user_id && $t->merchant_id) {
                (((User::find($t->requester_user_id)?->preferences ?? [])['notify_support'] ?? true) === false) ?: InboxNotification::create(['user_id' => $t->requester_user_id, 'type' => 'support', 'title' => 'Nouvelle réponse à '.$t->reference, 'link' => 'b:'.$t->merchant_id.':/assistance/'.$t->public_id]);
            } elseif ($t->requester_user_id) {
                Tenant::notifyUser(User::find($t->requester_user_id), 'ticket', 'Nouvelle réponse à '.$t->reference, $t->requester_role === 'customer' ? 's:/aide/discussions/'.$t->public_id : null);
            }
        }
        Tenant::audit($r, $internal ? 'ticket.internal_note' : 'ticket.replied', 'ticket', $t->reference);

        return $this->ticketShow($r, $id);
    }

    public function ticketAttachment(Request $r, string $id, int $message, int $index)
    {
        $t = $this->ticket($r, $id);
        $m = TicketMessage::where('ticket_id', $t->id)->whereKey($message)->firstOrFail();
        $a = ($m->attachments ?? [])[$index] ?? abort(404);
        Tenant::audit($r, 'ticket.attachment_viewed', 'ticket', $t->reference);

        return Storage::disk('local')->download($a['path'], $a['name'], ['Cache-Control' => 'private, no-store']);
    }

    public function ticketAction(Request $r, string $id)
    {
        $this->requirePerm($r, 'tickets.reply');
        $d = $r->validate(['action' => 'required|in:assign,resolve,reopen,escalate', 'assignee' => 'nullable|string', 'reason' => 'nullable|string|max:2000']);
        $t = $this->ticket($r, $id);
        $before = $t->only(['status', 'assignee_id']);
        switch ($d['action']) {
            case 'assign':
                $u = Tenant::usersWith($this->cid($r), 'tickets.reply')->firstWhere('public_id', $d['assignee'] ?? '') ?? throw DomainError::rule('assignee_invalid', 'Membre invalide.');
                $t->update(['assignee_id' => $u->id]);
                break;
            case 'resolve':
                $t->update(['status' => 'resolved', 'resolved_at' => now()]);
                break;
            case 'reopen':
                $t->update(['status' => 'open', 'resolved_at' => null]);
                break;
            case 'escalate':
                if (mb_strlen(trim($d['reason'] ?? '')) < 10) {
                    throw DomainError::rule('reason_required', 'Motif d\'escalade obligatoire.');
                }
                $t->update(['escalated_at' => now(), 'priority' => $t->priority === 'low' ? 'normal' : $t->priority]);
                TicketMessage::create(['ticket_id' => $t->id, 'author_id' => $r->user()->id, 'author_side' => 'agent', 'internal' => true, 'body' => 'Escalade plateforme : '.$d['reason']]);
                break;
        }
        Tenant::audit($r, 'ticket.'.$d['action'], 'ticket', $t->reference, $before, $t->only(['status', 'assignee_id']), $d['reason'] ?? null);

        return $this->ticketShow($r, $id);
    }
}
