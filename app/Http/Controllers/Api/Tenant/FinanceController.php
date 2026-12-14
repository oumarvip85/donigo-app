<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Domain\TenantFinance;
use App\Models\Claim;
use App\Models\CodCollection;
use App\Models\CourierProfile;
use App\Models\Membership;
use App\Models\MerchantOrganization;
use App\Models\MerchantRelation;
use App\Models\Promotion;
use App\Models\Proof;
use App\Models\Refund;
use App\Models\Shipment;
use App\Models\TenantPayout;
use App\Models\TenantPayoutLine;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Ledger;
use App\Support\Platform;
use App\Support\Tenant;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** D16/D17 remboursements, D21 reversements livreurs, D32 COD, D33 reversements commerçants, D22 promotions, D23 rapports. */
class FinanceController extends TenantController
{
    // ---------- D16 / D17 ----------
    private function refundRow(Refund $f, $names): array
    {
        $s = Shipment::find($f->shipment_id);

        return ['id' => $f->public_id, 'reference' => $f->reference, 'amount_xof' => (int) $f->amount_xof, 'reason' => $f->reason, 'method' => $f->method, 'status' => $f->status, 'note' => $f->note,
            'shipment' => $s?->reference, 'shipment_id' => $s?->public_id, 'customer' => $s ? $this->ownerLabel($s) : null, 'claim' => $f->claim_id ? Claim::whereKey($f->claim_id)->value('reference') : null,
            'prepared_by' => $names[$f->prepared_by] ?? null, 'approved_by' => $names[$f->approved_by] ?? null, 'processed_by' => $names[$f->processed_by] ?? null,
            'provider_reference' => $f->provider_reference, 'reject_reason' => $f->reject_reason, 'created_at' => $f->created_at, 'approved_at' => $f->approved_at, 'paid_at' => $f->paid_at];
    }

    public function refunds(Request $r)
    {
        $cid = $this->cid($r);
        $q = Refund::where('company_id', $cid)->when($r->status, fn ($q, $s) => $q->whereIn('status', (array) $s))->when($r->method, fn ($q, $m) => $q->where('method', $m))
            ->when($r->from, fn ($q, $f) => $q->where('created_at', '>=', $f))->when($r->to, fn ($q, $t) => $q->where('created_at', '<=', Carbon::parse($t)->endOfDay()))->orderByDesc('id');
        $names = fn ($items) => User::whereIn('id', collect($items)->flatMap(fn ($f) => [$f->prepared_by, $f->approved_by, $f->processed_by])->filter())->pluck('name', 'id');
        if ($r->query('format') === 'csv') {
            $all = $q->get();
            $n = $names($all);

            return $this->csv($r, 'remboursements.csv', ['Référence', 'Commande', 'Client', 'Montant XOF', 'Motif', 'Moyen', 'État', 'Référence paiement', 'Créé le'],
                $all->map(function ($f) use ($n) {
                    $x = $this->refundRow($f, $n);

                    return [$x['reference'], $x['shipment'], $x['customer'], $x['amount_xof'], $x['reason'], $x['method'], $x['status'], $x['provider_reference'], $f->created_at->toIso8601String()];
                }), 'refunds.exported');
        }
        $p = $q->paginate(Platform::perPage($r));
        $all = Refund::where('company_id', $cid);

        return response()->json(['kpis' => ['requested_xof' => (int) (clone $all)->where('status', 'requested')->sum('amount_xof'), 'approved_xof' => (int) (clone $all)->where('status', 'approved')->sum('amount_xof'), 'paid_xof' => (int) (clone $all)->where('status', 'paid')->sum('amount_xof')],
            'data' => collect($p->items())->map(fn ($f) => $this->refundRow($f, $names($p->items()))), 'meta' => $this->meta($p)]);
    }

    public function refund(Request $r, string $id)
    {
        $f = Refund::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        $s = Shipment::find($f->shipment_id);

        return response()->json(['data' => $this->refundRow($f, User::whereIn('id', array_filter([$f->prepared_by, $f->approved_by, $f->processed_by]))->pluck('name', 'id')) + [
            'shipment_detail' => $this->shipmentRow($s) + ['payment_status' => $s->payment_status, 'paid_xof' => (int) $s->paid_xof, 'refundable_xof' => TenantFinance::refundable($s)],
            'mine' => $f->prepared_by === $r->user()->id, 'has_proof' => (bool) $f->proof_path]]);
    }

    /** Pré-remplissage D17 depuis une mission ou une réclamation approuvée. */
    public function refundContext(Request $r)
    {
        $s = $this->shipment($r, (string) $r->query('shipment'));
        $c = $r->query('claim') ? Claim::where('company_id', $this->cid($r))->where('public_id', $r->query('claim'))->first() : null;

        return response()->json(['data' => $this->shipmentRow($s) + ['payment_status' => $s->payment_status, 'paid_xof' => (int) $s->paid_xof, 'refundable_xof' => TenantFinance::refundable($s),
            'claim' => $c ? ['id' => $c->public_id, 'reference' => $c->reference, 'status' => $c->status, 'amount_approved_xof' => $c->amount_approved_xof] : null]]);
    }

    public function createRefund(Request $r)
    {
        $this->requirePerm($r, 'refunds.prepare');
        $d = $r->validate(['shipment' => 'required|string', 'claim' => 'nullable|string', 'amount_xof' => 'required|integer|min:1', 'reason' => 'required|in:claim,cancellation,service_failure,duplicate_payment,goodwill,other',
            'method' => 'required|in:original_method,mobile_money,cash,bank_transfer', 'note' => 'nullable|string|max:2000']);
        $s = $this->shipment($r, $d['shipment']);
        $claimId = null;
        if (! empty($d['claim'])) {
            $c = Claim::where(['company_id' => $this->cid($r), 'shipment_id' => $s->id])->where('public_id', $d['claim'])->firstOrFail();
            if ($c->status !== 'approved') {
                throw DomainError::rule('claim_not_approved', 'La réclamation doit être approuvée.');
            }
            $already = (int) Refund::where('claim_id', $c->id)->whereIn('status', ['requested', 'approved', 'paid'])->sum('amount_xof');
            if ($c->amount_approved_xof < $d['amount_xof'] + $already) {
                throw DomainError::rule('over_claim', 'Montant supérieur au montant approuvé de la réclamation.');
            }
            $claimId = $c->id;
        }
        $f = TenantFinance::requestRefund($s, $r->user(), $d + ['claim_id' => $claimId]);
        Tenant::notify($f->company_id, 'refunds.approve', 'refund', 'Remboursement '.$f->reference.' à valider', '/pro/remboursements/'.$f->public_id, 'refund:'.$f->id);
        Tenant::audit($r, 'refund.requested', 'refund', $f->reference, after: ['amount' => $f->amount_xof, 'shipment' => $s->reference]);

        return response()->json(['data' => ['id' => $f->public_id, 'reference' => $f->reference]], 201);
    }

    public function refundAction(Request $r, string $id)
    {
        $d = $r->validate(['action' => 'required|in:approve,reject,confirm', 'reason' => 'nullable|string|max:2000', 'reference' => 'nullable|string|max:120', 'proof' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:8192']);
        $f = Refund::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        if ($d['action'] === 'confirm') {
            $this->requirePerm($r, 'refunds.confirm');
            if (empty($d['reference']) || ! $r->hasFile('proof')) {
                throw DomainError::rule('proof_required', 'Référence fournisseur et preuve obligatoires.');
            }
            $f = TenantFinance::confirmRefund($f, $r->user(), trim($d['reference']), $r->file('proof'));
        } else {
            $this->requirePerm($r, 'refunds.approve');
            if ($d['action'] === 'reject' && mb_strlen(trim($d['reason'] ?? '')) < 10) {
                throw DomainError::rule('reason_required', 'Motif de refus obligatoire.');
            }
            $f = TenantFinance::decideRefund($f, $r->user(), $d['action'] === 'approve', $d['reason'] ?? null);
        }
        Tenant::audit($r, 'refund.'.$d['action'], 'refund', $f->reference, after: ['status' => $f->status, 'reference' => $f->provider_reference], reason: $d['reason'] ?? null);

        return response()->json(['data' => ['status' => $f->status]]);
    }

    public function refundProof(Request $r, string $id)
    {
        $this->requirePerm($r, 'refunds.read');
        $f = Refund::where('company_id', $this->cid($r))->where('public_id', $id)->whereNotNull('proof_path')->firstOrFail();
        Tenant::audit($r, 'refund.proof_viewed', 'refund', $f->reference);

        return Storage::disk('local')->download($f->proof_path, $f->reference.'-preuve.'.pathinfo($f->proof_path, PATHINFO_EXTENSION));
    }

    // ---------- D21 / D33 ----------
    private function payoutRow(TenantPayout $p): array
    {
        $names = User::whereIn('id', array_filter([$p->prepared_by, $p->approved_by, $p->confirmed_by]))->pluck('name', 'id');
        $lines = TenantPayoutLine::where('payout_id', $p->id)->get();

        return ['id' => $p->public_id, 'reference' => $p->reference, 'kind' => $p->kind, 'status' => $p->status, 'gross_xof' => (int) $p->gross_xof, 'fees_xof' => (int) $p->fees_xof, 'net_xof' => (int) $p->net_xof,
            'prepared_by' => $names[$p->prepared_by] ?? null, 'approved_by' => $names[$p->approved_by] ?? null, 'confirmed_by' => $names[$p->confirmed_by] ?? null,
            'proof_reference' => $p->proof_reference, 'reject_reason' => $p->reject_reason, 'created_at' => $p->created_at, 'approved_at' => $p->approved_at, 'paid_at' => $p->paid_at,
            'mine' => $p->prepared_by === request()->user()->id,
            'by_merchant' => $p->kind === 'merchant' && $p->prepared_by && ! Membership::where(['user_id' => $p->prepared_by, 'scope' => 'tenant', 'scope_id' => $p->company_id])->exists(),
            'lines' => $lines->map(fn ($l) => ['beneficiary' => $l->beneficiary_type === 'courier' ? CourierProfile::with('user:id,name')->find($l->beneficiary_id)?->user?->name : MerchantOrganization::whereKey($l->beneficiary_id)->value('name'),
                'masked' => $l->beneficiary_masked, 'gross_xof' => (int) $l->gross_xof, 'fees_xof' => (int) $l->fees_xof, 'net_xof' => (int) $l->net_xof, 'items' => $l->items])];
    }

    public function courierPayouts(Request $r)
    {
        $cid = $this->cid($r);
        $couriers = CourierProfile::where('company_id', $cid)->with('user:id,name')->get()->map(function ($c) use ($cid) {
            $acc = TenantFinance::activeAccount('courier', $c->id);

            return ['id' => $c->public_id, 'name' => $c->user?->name, 'missions' => Shipment::where(['company_id' => $cid, 'courier_id' => $c->id, 'status' => 'DELIVERED'])->count(),
                'due_xof' => TenantFinance::courierDue($c->id), 'reserved_xof' => -1 * Ledger::balance("courier:{$c->id}:reserved"),
                'account' => $acc?->masked, 'method' => $acc?->method, 'account_verified' => (bool) $acc?->verified_at];
        })->filter(fn ($x) => $x['due_xof'] > 0 || $x['reserved_xof'] > 0)->values();
        $batches = TenantPayout::where(['company_id' => $cid, 'kind' => 'courier'])->when($r->status, fn ($q, $s) => $q->where('status', $s))
            ->when($r->from, fn ($q, $f) => $q->where('created_at', '>=', $f))->when($r->to, fn ($q, $t) => $q->where('created_at', '<=', Carbon::parse($t)->endOfDay()))->orderByDesc('id');
        if ($r->query('format') === 'csv') {
            return $this->csv($r, 'reversements-livreurs.csv', ['Lot', 'Statut', 'Brut XOF', 'Net XOF', 'Référence paiement', 'Créé le', 'Versé le'],
                $batches->get()->map(fn ($p) => [$p->reference, $p->status, $p->gross_xof, $p->net_xof, $p->proof_reference, $p->created_at->toIso8601String(), $p->paid_at?->toIso8601String()]), 'courier_payouts.exported');
        }
        $p = $batches->paginate(Platform::perPage($r));

        return response()->json(['kpis' => ['due_xof' => (int) $couriers->sum('due_xof'), 'scheduled_xof' => (int) TenantPayout::where(['company_id' => $cid, 'kind' => 'courier'])->whereIn('status', ['prepared', 'approved'])->sum('net_xof'),
            'paid_xof' => (int) TenantPayout::where(['company_id' => $cid, 'kind' => 'courier', 'status' => 'paid'])->sum('net_xof')],
            'pay_rule' => Tenant::settings($cid)['courier_pay'],
            'balances' => $couriers, 'data' => collect($p->items())->map(fn ($x) => $this->payoutRow($x)), 'meta' => $this->meta($p)]);
    }

    public function prepareCourierPayout(Request $r)
    {
        $this->requirePerm($r, 'payouts.prepare');
        $d = $r->validate(['couriers' => 'required|array|min:1|max:200', 'couriers.*' => 'string', 'confirm' => 'accepted']);
        $p = TenantFinance::prepareCourierBatch($this->cid($r), $d['couriers'], $r->user());
        Tenant::notify($p->company_id, 'payouts.approve', 'payout', 'Lot '.$p->reference.' à approuver', '/pro/reversements-livreurs', 'payout:'.$p->id);
        Tenant::audit($r, 'payout.prepared', 'payout', $p->reference, after: ['kind' => 'courier', 'net' => $p->net_xof]);

        return response()->json(['data' => $this->payoutRow($p)], 201);
    }

    public function payout(Request $r, string $id)
    {
        $this->requirePerm($r, 'payouts.read');

        return response()->json(['data' => $this->payoutRow(TenantPayout::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail())]);
    }

    public function payoutAction(Request $r, string $id)
    {
        $d = $r->validate(['action' => 'required|in:approve,reject,confirm', 'reason' => 'nullable|string|max:2000', 'reference' => 'nullable|string|max:120', 'proof' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:8192', 'confirm' => 'accepted']);
        $p = TenantPayout::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        if ($d['action'] === 'confirm') {
            $this->requirePerm($r, 'payouts.confirm');
            if (empty($d['reference']) || ! $r->hasFile('proof')) {
                throw DomainError::rule('proof_required', 'Référence de paiement et preuve obligatoires.');
            }
            $p = TenantFinance::confirm($p, $r->user(), trim($d['reference']), $r->file('proof'));
        } else {
            $this->requirePerm($r, 'payouts.approve');
            if ($d['action'] === 'reject') {
                if (mb_strlen(trim($d['reason'] ?? '')) < 10) {
                    throw DomainError::rule('reason_required', 'Motif de refus obligatoire.');
                }
                $p = TenantFinance::reject($p, $r->user(), $d['reason']);
            } else {
                $p = TenantFinance::approve($p, $r->user());
            }
        }
        Tenant::audit($r, 'payout.'.$d['action'], 'payout', $p->reference, after: ['status' => $p->status, 'reference' => $p->proof_reference], reason: $d['reason'] ?? null);

        return response()->json(['data' => $this->payoutRow($p)]);
    }

    public function merchantPayouts(Request $r)
    {
        $cid = $this->cid($r);
        $merchants = MerchantRelation::where('company_id', $cid)->get()->map(function ($rel) use ($cid) {
            $m = MerchantOrganization::find($rel->merchant_id);
            $acc = TenantFinance::activeAccount('merchant', $m->id);

            return ['id' => $m->public_id, 'relation' => $rel->public_id, 'name' => $m->name,
                'due_xof' => -1 * Ledger::balance(TenantFinance::codPending($cid, $m->id)) + -1 * Ledger::balance(TenantFinance::codAvailable($cid, $m->id)),
                'available_xof' => -1 * Ledger::balance(TenantFinance::codAvailable($cid, $m->id)), 'reserved_xof' => -1 * Ledger::balance(TenantFinance::codReserved($cid, $m->id)),
                'account' => $acc?->masked, 'account_verified' => (bool) $acc?->verified_at,
                'reconciled' => CodCollection::where(['company_id' => $cid, 'merchant_id' => $m->id, 'status' => 'reconciled'])->whereNull('payout_id')->get()
                    ->map(fn ($c) => ['id' => $c->public_id, 'shipment' => Shipment::whereKey($c->shipment_id)->value('reference'), 'amount_xof' => (int) $c->remitted_xof, 'reconciled_at' => $c->reconciled_at])];
        })->filter(fn ($x) => $x['due_xof'] > 0 || $x['reserved_xof'] > 0 || count($x['reconciled']))->values();
        $q = TenantPayout::where(['company_id' => $cid, 'kind' => 'merchant'])->when($r->status, fn ($q, $s) => $q->where('status', $s))
            ->when($r->merchant, fn ($q, $m) => $q->whereIn('id', TenantPayoutLine::where('beneficiary_type', 'merchant')->whereIn('beneficiary_id', MerchantOrganization::where('public_id', $m)->select('id'))->select('payout_id')))
            ->when($r->from, fn ($q, $f) => $q->where('created_at', '>=', $f))->when($r->to, fn ($q, $t) => $q->where('created_at', '<=', Carbon::parse($t)->endOfDay()))->orderByDesc('id');
        if ($r->query('format') === 'csv') {
            return $this->csv($r, 'reversements-commercants.csv', ['Lot', 'Commerce', 'COD rapprochés XOF', 'Frais XOF', 'Net XOF', 'Bénéficiaire (masqué)', 'État', 'Référence paiement'],
                $q->get()->map(function ($p) {
                    $x = $this->payoutRow($p);
                    $l = $x['lines'][0] ?? [];

                    return [$x['reference'], $l['beneficiary'] ?? '', $x['gross_xof'], $x['fees_xof'], $x['net_xof'], $l['masked'] ?? '', $x['status'], $x['proof_reference']];
                }), 'merchant_payouts.exported');
        }
        $p = $q->paginate(Platform::perPage($r));

        return response()->json(['kpis' => ['due_xof' => (int) $merchants->sum('due_xof'), 'available_xof' => (int) $merchants->sum('available_xof'), 'reserved_xof' => (int) $merchants->sum('reserved_xof'),
            'paid_xof' => (int) TenantPayout::where(['company_id' => $cid, 'kind' => 'merchant', 'status' => 'paid'])->sum('net_xof')],
            'merchants' => $merchants, 'data' => collect($p->items())->map(fn ($x) => $this->payoutRow($x)), 'meta' => $this->meta($p)]);
    }

    public function prepareMerchantPayout(Request $r)
    {
        $this->requirePerm($r, 'payouts.prepare');
        $d = $r->validate(['merchant' => 'required|string', 'cods' => 'required|array|min:1|max:500', 'cods.*' => 'string', 'confirm' => 'accepted']);
        $p = TenantFinance::prepareMerchantBatch($this->cid($r), $d['merchant'], $d['cods'], $r->user());
        Tenant::notify($p->company_id, 'payouts.approve', 'payout', 'Lot '.$p->reference.' à approuver', '/pro/reversements-commercants', 'payout:'.$p->id);
        Tenant::audit($r, 'payout.prepared', 'payout', $p->reference, after: ['kind' => 'merchant', 'net' => $p->net_xof]);

        return response()->json(['data' => $this->payoutRow($p)], 201);
    }

    // ---------- D32 ----------
    private function codRow(CodCollection $c): array
    {
        $s = Shipment::find($c->shipment_id);
        $courier = $c->courier_id ? CourierProfile::with('user:id,name')->find($c->courier_id) : null;

        return ['id' => $c->public_id, 'shipment' => $s?->reference, 'shipment_id' => $s?->public_id, 'merchant' => MerchantOrganization::whereKey($c->merchant_id)->value('name'),
            'courier' => $courier?->user?->name, 'courier_id' => $courier?->public_id, 'goods_xof' => (int) $c->expected_xof, 'transport_xof' => (int) ($s?->price_xof ?? 0), 'transport_status' => $s?->payment_status,
            'method' => $c->method, 'expected_xof' => (int) $c->expected_xof, 'collected_xof' => $c->collected_xof, 'remitted_xof' => $c->remitted_xof,
            'gap_xof' => $c->collected_xof !== null ? (int) $c->expected_xof - (int) ($c->remitted_xof ?? $c->collected_xof) : null,
            'status' => $c->status, 'discrepancy_note' => $c->discrepancy_note, 'remit_reference' => $c->remit_reference, 'collected_at' => $c->collected_at, 'remitted_at' => $c->remitted_at, 'reconciled_at' => $c->reconciled_at,
            'debt' => in_array($c->status, ['collected', 'discrepancy'], true) || ($c->status === 'reconciled' && (int) $c->collected_xof > (int) $c->remitted_xof)];
    }

    public function cod(Request $r)
    {
        $cid = $this->cid($r);
        $q = CodCollection::where('company_id', $cid)->when($r->status, fn ($q, $s) => $q->whereIn('status', (array) $s))->when($r->method, fn ($q, $m) => $q->where('method', $m))
            ->when($r->courier, fn ($q, $c) => $q->whereIn('courier_id', CourierProfile::where('public_id', $c)->select('id')))
            ->when($r->merchant, fn ($q, $m) => $q->whereIn('merchant_id', MerchantOrganization::where('public_id', $m)->select('id')))
            ->when($r->from, fn ($q, $f) => $q->where('created_at', '>=', $f))->when($r->to, fn ($q, $t) => $q->where('created_at', '<=', Carbon::parse($t)->endOfDay()))->orderByDesc('id');
        if ($r->query('format') === 'csv') {
            return $this->csv($r, 'encaissements-cod.csv', ['Envoi', 'Commerce', 'Livreur', 'Valeur marchandise', 'Transport (séparé)', 'Mode', 'Encaissé', 'Remis', 'Écart', 'État'],
                $q->get()->map(function ($c) {
                    $x = $this->codRow($c);

                    return [$x['shipment'], $x['merchant'], $x['courier'], $x['goods_xof'], $x['transport_xof'], $x['method'], $x['collected_xof'], $x['remitted_xof'], $x['gap_xof'], $x['status']];
                }), 'cod.exported');
        }
        $p = $q->paginate(Platform::perPage($r));
        $all = CodCollection::where('company_id', $cid);

        return response()->json(['kpis' => ['expected_xof' => (int) (clone $all)->whereIn('status', ['expected'])->sum('expected_xof'), 'collected_xof' => (int) (clone $all)->whereNotNull('collected_xof')->sum('collected_xof'),
            'remitted_xof' => (int) (clone $all)->whereNotNull('remitted_xof')->sum('remitted_xof'), 'unreconciled' => (clone $all)->whereIn('status', ['collected', 'remitted', 'discrepancy'])->count()],
            'couriers' => CourierProfile::where('company_id', $cid)->whereIn('id', (clone $all)->whereNotNull('courier_id')->select('courier_id'))->with('user:id,name')->get()->map(fn ($c) => ['value' => $c->public_id, 'label' => $c->user?->name]),
            'merchants' => MerchantOrganization::whereIn('id', (clone $all)->select('merchant_id'))->get()->map(fn ($m) => ['value' => $m->public_id, 'label' => $m->name]),
            'data' => collect($p->items())->map(fn ($c) => $this->codRow($c)), 'meta' => $this->meta($p)]);
    }

    public function codShow(Request $r, string $id)
    {
        $c = CodCollection::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        $s = Shipment::find($c->shipment_id)->load('events');

        return response()->json(['data' => $this->codRow($c) + ['has_receipt' => (bool) $c->receipt_path,
            'timeline' => $s->events->map(fn ($e) => ['label' => self::STATUS_LABELS[$e->to_status] ?? $e->type, 'at' => $e->occurred_at, 'note' => $e->note]),
            'proofs' => Proof::where('shipment_id', $s->id)->get()->map(fn ($p) => ['id' => $p->public_id, 'stage' => $p->stage, 'type' => $p->type, 'has_file' => (bool) $p->path])]]);
    }

    public function codAction(Request $r, string $id)
    {
        $d = $r->validate(['action' => 'required|in:remit,reconcile,flag', 'amount_xof' => 'nullable|integer|min:0', 'reference' => 'nullable|string|max:120', 'note' => 'nullable|string|max:2000', 'receipt' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:8192', 'confirm' => 'accepted']);
        $c = CodCollection::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        if ($d['action'] === 'remit') {
            $this->requirePerm($r, 'cod.record');
            if (! isset($d['amount_xof']) || empty($d['reference'])) {
                throw DomainError::rule('fields_required', 'Montant et référence de remise obligatoires.');
            }
            $path = $r->hasFile('receipt') ? $r->file('receipt')->store('cod-receipts/'.$c->company_id, 'local') : null;
            $c = TenantFinance::remit($c, $r->user(), (int) $d['amount_xof'], trim($d['reference']), $path);
        } else {
            $this->requirePerm($r, 'cod.reconcile');
            if ($d['action'] === 'flag') {
                if (mb_strlen(trim($d['note'] ?? '')) < 10) {
                    throw DomainError::rule('note_required', 'Décrivez l\'écart (10 caractères minimum).');
                }
                $c = TenantFinance::flag($c, $d['note']);
            } else {
                $c = TenantFinance::reconcile($c, $r->user(), $d['note'] ?? null);
            }
        }
        Tenant::audit($r, 'cod.'.$d['action'], 'cod', $c->public_id, after: ['status' => $c->status, 'remitted' => $c->remitted_xof], reason: $d['note'] ?? null);

        return response()->json(['data' => $this->codRow($c)]);
    }

    public function codReceipt(Request $r, string $id)
    {
        $c = CodCollection::where('company_id', $this->cid($r))->where('public_id', $id)->whereNotNull('receipt_path')->firstOrFail();
        Tenant::audit($r, 'cod.receipt_viewed', 'cod', $c->public_id);

        return Storage::disk('local')->download($c->receipt_path, 'recu-cod.'.pathinfo($c->receipt_path, PATHINFO_EXTENSION));
    }

    // ---------- D22 ----------
    public function promotions(Request $r)
    {
        $cid = $this->cid($r);
        $q = Promotion::where('company_id', $cid)->when($r->q, fn ($q, $s) => $q->where('code', 'like', '%'.strtoupper($s).'%'))->when($r->status, fn ($q, $s) => $q->where('status', $s))->orderByDesc('id');
        $p = $q->paginate(Platform::perPage($r));

        return response()->json(['data' => collect($p->items())->map(fn ($x) => $x->only(['public_id', 'code', 'type', 'value', 'max_discount_xof', 'min_order_xof', 'starts_at', 'ends_at', 'max_uses', 'per_user_limit', 'used_count', 'status'])
            + ['id' => $x->public_id, 'expired' => $x->ends_at && Carbon::parse($x->ends_at)->isPast(), 'exhausted' => $x->max_uses && $x->used_count >= $x->max_uses]), 'meta' => $this->meta($p)]);
    }

    public function savePromotion(Request $r, ?string $id = null)
    {
        $this->requirePerm($r, 'promotions.update');
        $d = $r->validate(['code' => 'required|string|max:40|regex:/^[A-Z0-9_-]+$/i', 'type' => 'required|in:percent,fixed', 'value' => 'required|integer|min:1', 'max_discount_xof' => 'nullable|integer|min:1',
            'min_order_xof' => 'nullable|integer|min:0', 'starts_at' => 'required|date', 'ends_at' => 'nullable|date|after:starts_at', 'max_uses' => 'nullable|integer|min:1', 'per_user_limit' => 'nullable|integer|min:1']);
        if ($d['type'] === 'percent' && $d['value'] > 10000) {
            throw DomainError::rule('value_invalid', 'Pourcentage maximum 100 %.');
        }
        $d['code'] = strtoupper($d['code']);
        $cid = $this->cid($r);
        $dup = Promotion::where('code', $d['code'])->when($id, fn ($q) => $q->where('public_id', '!=', $id))->exists();
        if ($dup) {
            throw DomainError::conflict('duplicate_code', 'Ce code existe déjà.');
        }
        if ($id) {
            $p = Promotion::where('company_id', $cid)->where('public_id', $id)->firstOrFail();
            $before = $p->only(array_keys($d));
            $p->update($d);
        } else {
            $before = null;
            $p = Promotion::create($d + ['company_id' => $cid, 'priority' => 100, 'status' => 'active', 'created_by' => $r->user()->id]);
        }
        Tenant::audit($r, $id ? 'promotion.updated' : 'promotion.created', 'promotion', $p->code, $before, $d);

        return response()->json(['data' => ['id' => $p->public_id]], $id ? 200 : 201);
    }

    public function togglePromotion(Request $r, string $id)
    {
        $this->requirePerm($r, 'promotions.update');
        $r->validate(['confirm' => 'accepted']);
        $p = Promotion::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        $p->update(['status' => $p->status === 'active' ? 'disabled' : 'active']);
        Tenant::audit($r, 'promotion.'.$p->status, 'promotion', $p->code);

        return response()->json(['data' => ['status' => $p->status]]);
    }

    // ---------- D23 ----------
    /** Métriques définies : période sur date de création (UTC), dénominateurs explicites. */
    private function report(Request $r): array
    {
        $cid = $this->cid($r);
        $from = Carbon::parse($r->query('from', now()->subDays(29)->toDateString()))->startOfDay();
        $to = Carbon::parse($r->query('to', now()->toDateString()))->endOfDay();
        if ($from->gt($to) || $from->diffInDays($to) > 366) {
            throw DomainError::rule('period_invalid', 'Période invalide (366 jours maximum).');
        }
        $q = fn () => Shipment::where('company_id', $cid)->whereNotIn('status', ['DRAFT', 'QUOTED'])->whereBetween('created_at', [$from, $to])
            ->when($r->zone, fn ($q, $z) => $q->where('zone', $z))->when($r->service, fn ($q, $s) => $q->where('service', $s));
        $total = $q()->count();
        $delivered = $q()->where('status', 'DELIVERED');
        $nDelivered = (clone $delivered)->count();
        $withDue = (clone $delivered)->whereNotNull('due_at')->count();
        $onTime = (clone $delivered)->whereNotNull('due_at')->whereColumn('delivered_at', '<=', 'due_at')->count();
        $failed = $q()->where(fn ($w) => $w->where('attempts', '>', 0)->orWhereIn('status', ['RETURNED', 'RETURNING', 'RETURN_PENDING']))->count();
        $closed = $q()->whereIn('status', ['DELIVERED', 'RETURNED', 'CANCELLED', 'RETURN_PENDING', 'RETURNING'])->count() + $q()->where('attempts', '>', 0)->whereNotIn('status', ['DELIVERED', 'RETURNED', 'CANCELLED', 'RETURN_PENDING', 'RETURNING'])->count();
        $revenue = (int) (clone $delivered)->sum('price_xof');
        $days = [];
        foreach ($q()->get(['created_at', 'status', 'price_xof']) as $s) {
            $k = $s->created_at->timezone('Africa/Abidjan')->toDateString();
            $days[$k] ??= ['day' => $k, 'orders' => 0, 'delivered' => 0, 'revenue_xof' => 0];
            $days[$k]['orders']++;
            if ($s->status === 'DELIVERED') {
                $days[$k]['delivered']++;
                $days[$k]['revenue_xof'] += (int) $s->price_xof;
            }
        }
        ksort($days);

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'zone' => $r->zone, 'service' => $r->service],
            'kpis' => ['orders' => $total, 'revenue_xof' => $revenue, 'punctuality' => $withDue ? round(100 * $onTime / $withDue, 1) : null, 'failure_rate' => $closed ? round(100 * $failed / $closed, 1) : null],
            'definitions' => [
                'orders' => 'Envois confirmés créés sur la période (hors brouillons et devis).',
                'revenue_xof' => 'Somme des prix figés des envois livrés créés sur la période (frais de transport, hors COD).',
                'punctuality' => 'Livrés avant l\'échéance / livrés avec échéance ('.$withDue.').',
                'failure_rate' => 'Envois avec tentative échouée ou retour / envois clos ou en échec ('.$closed.').',
            ],
            'by_status' => $q()->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status'),
            'by_service' => $q()->selectRaw('service, count(*) n')->groupBy('service')->pluck('n', 'service'),
            'daily' => array_values($days),
            'ledger_check' => ['delivered_count' => $nDelivered, 'delivered_revenue_xof' => $revenue],
        ];
    }

    public function reports(Request $r)
    {
        $data = $this->report($r);
        $cid = $this->cid($r);
        if ($r->query('format') === 'csv') {
            return $this->csv($r, 'rapport.csv', ['Jour', 'Commandes', 'Livrées', 'Revenus XOF'], collect($data['daily'])->map(fn ($d) => [$d['day'], $d['orders'], $d['delivered'], $d['revenue_xof']]), 'report.exported');
        }
        if ($r->query('format') === 'pdf') {
            $this->requirePerm($r, 'exports.create');
            Tenant::audit($r, 'report.exported_pdf', 'export', null, after: $data['period']);
            $html = view('pdf.report', ['d' => $data, 'company' => Tenant::company($r)->trade_name, 'generated' => now()->timezone('Africa/Abidjan')])->render();
            $pdf = new Dompdf(['isRemoteEnabled' => false]);
            $pdf->loadHtml($html, 'UTF-8');
            $pdf->setPaper('A4');
            $pdf->render();

            return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="rapport-'.$data['period']['from'].'-'.$data['period']['to'].'.pdf"']);
        }

        return response()->json($data + ['zones' => Shipment::where('company_id', $cid)->whereNotNull('zone')->distinct()->pluck('zone'), 'services' => Shipment::where('company_id', $cid)->whereNotNull('service')->distinct()->pluck('service')]);
    }
}
