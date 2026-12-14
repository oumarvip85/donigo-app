<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Domain\MerchantShipping;
use App\Domain\TenantFinance;
use App\Http\Controllers\Controller;
use App\Models\CodCollection;
use App\Models\DeliveryCompany;
use App\Models\MerchantInvoice;
use App\Models\MerchantOrganization;
use App\Models\MerchantRelation;
use App\Models\MerchantTerms;
use App\Models\PayoutAccount;
use App\Models\Shipment;
use App\Models\TenantPayout;
use App\Models\TenantPayoutLine;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Ledger;
use App\Support\Merchant;
use App\Support\Otp;
use App\Support\PdfDoc;
use App\Support\Platform;
use App\Support\Tenant;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** B13–B16, B21–B23 : factures, dépenses, facturation, encaissements COD et reversements. Lecture du registre de l'organisation seule. */
class FinanceController extends Controller
{
    private function companies(): array
    {
        return DeliveryCompany::pluck('trade_name', 'id')->all();
    }

    // ---------- Factures ----------
    private function invRow(MerchantInvoice $i, array $names): array
    {
        $status = $i->status === 'issued' && $i->due_on->lt(now()->startOfDay()) ? 'overdue' : $i->status;

        return ['id' => $i->public_id, 'number' => $i->number, 'carrier' => $names[$i->company_id] ?? '—', 'period_start' => $i->period_start->toDateString(), 'period_end' => $i->period_end->toDateString(),
            'due_on' => $i->due_on->toDateString(), 'amount_xof' => (int) $i->amount_xof, 'status' => $status, 'paid_at' => $i->paid_at];
    }

    public function invoices(Request $r)
    {
        $mid = Merchant::id($r);
        $q = MerchantInvoice::where('merchant_id', $mid)
            ->when($r->query('status') === 'due', fn ($w) => $w->where('status', 'issued'))->when($r->query('status') === 'paid', fn ($w) => $w->where('status', 'paid'))
            ->when($r->query('month'), fn ($w, $m) => $w->where('period_start', 'like', substr($m, 0, 7).'%'))->latest('period_start')->latest('id');
        $p = $q->paginate(Platform::perPage($r));
        $names = $this->companies();

        return response()->json(['balance_due_xof' => (int) MerchantInvoice::where(['merchant_id' => $mid, 'status' => 'issued'])->sum('amount_xof'),
            'overdue' => MerchantInvoice::where(['merchant_id' => $mid, 'status' => 'issued'])->where('due_on', '<', now()->toDateString())->count(),
            'data' => collect($p->items())->map(fn ($i) => $this->invRow($i, $names)), 'meta' => ['page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'total' => $p->total()]]);
    }

    private function invoice(Request $r, string $id): MerchantInvoice
    {
        return MerchantInvoice::where(['merchant_id' => Merchant::id($r), 'public_id' => $id])->firstOrFail();
    }

    public function showInvoice(Request $r, string $id)
    {
        $i = $this->invoice($r, $id);

        return response()->json(['data' => $this->invRow($i, $this->companies()) + ['lines' => $i->lines, 'issuer' => $i->issuer, 'billing' => $i->billing, 'payment_reference' => $i->payment_reference,
            'payment_methods' => MerchantShipping::onlinePaymentAvailable() ? ['online'] : [],
            'payment_note' => MerchantShipping::onlinePaymentAvailable() ? null : 'Aucun moyen de paiement en ligne configuré : réglez selon les modalités de votre contrat ; le transporteur enregistre le règlement et votre reçu apparaît ici.']]);
    }

    public function invoicePdf(Request $r, string $id)
    {
        $i = $this->invoice($r, $id);
        Merchant::audit($r, 'invoice.downloaded', 'merchant_invoice', $i->number);

        return PdfDoc::download('pdf.merchant-invoice', ['i' => $i, 'receipt' => false], $i->number.'.pdf');
    }

    public function invoiceReceipt(Request $r, string $id)
    {
        $i = $this->invoice($r, $id);
        if ($i->status !== 'paid') {
            throw DomainError::conflict('not_paid', 'Reçu disponible uniquement après règlement rapproché.');
        }

        return PdfDoc::download('pdf.merchant-invoice', ['i' => $i, 'receipt' => true], 'recu-'.$i->number.'.pdf');
    }

    /** Paiement en ligne : aucun fournisseur configuré (BLOQUÉ). Un retour navigateur ne marque jamais la facture payée. */
    public function payInvoice(Request $r, string $id)
    {
        $i = $this->invoice($r, $id);
        if ($i->status !== 'issued') {
            throw DomainError::conflict('invoice_state', 'Facture déjà réglée.');
        }
        if (! MerchantShipping::onlinePaymentAvailable()) {
            throw DomainError::conflict('payment_unavailable', 'Aucun moyen de paiement en ligne configuré.');
        }
        throw DomainError::conflict('payment_unavailable', 'Fournisseur de paiement non branché.');
    }

    public function exportInvoices(Request $r)
    {
        $names = $this->companies();
        $rows = MerchantInvoice::where('merchant_id', Merchant::id($r))->orderBy('period_start')->get();
        Merchant::audit($r, 'invoices.exported', 'merchant_invoice', null, after: ['count' => $rows->count()]);

        return Platform::csv('factures.csv', ['Numéro', 'Transporteur', 'Début', 'Fin', 'Échéance', 'Montant XOF', 'Statut', 'Réglée le', 'Référence règlement'],
            $rows->map(fn ($i) => [$i->number, $names[$i->company_id] ?? '', $i->period_start->toDateString(), $i->period_end->toDateString(), $i->due_on->toDateString(), $i->amount_xof, $i->status, $i->paid_at?->toIso8601String(), $i->payment_reference]));
    }

    // ---------- B15 dépenses ----------
    private function period(Request $r): array
    {
        $d = $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $to = isset($d['to']) ? Carbon::parse($d['to'])->endOfDay() : now()->endOfDay();
        $from = isset($d['from']) ? Carbon::parse($d['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();
        if ($from->diffInDays($to) > 366) {
            throw DomainError::rule('period_too_long', 'Période limitée à un an.');
        }

        return [$from, $to];
    }

    private function spendQuery(Request $r, Carbon $from, Carbon $to)
    {
        return Shipment::where(['owner_type' => 'merchant', 'owner_id' => Merchant::id($r)])->whereNotIn('status', ['CANCELLED', 'AWAITING_PAYMENT'])->whereBetween('created_at', [$from, $to]);
    }

    public function expenses(Request $r)
    {
        [$from, $to] = $this->period($r);
        $rows = $this->spendQuery($r, $from, $to)->get(['public_id', 'reference', 'service', 'price_xof', 'created_by', 'created_at', 'invoice_id', 'billing_mode', 'status']);
        $users = User::whereIn('id', $rows->pluck('created_by')->filter()->unique())->pluck('name', 'id');
        $daily = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $daily[$d->toDateString()] = 0;
        }
        foreach ($rows as $s) {
            $daily[$s->created_at->toDateString()] = ($daily[$s->created_at->toDateString()] ?? 0) + (int) $s->price_xof;
        }
        $inv = MerchantInvoice::whereIn('id', $rows->pluck('invoice_id')->filter()->unique())->pluck('public_id', 'id');
        $numbers = MerchantInvoice::whereIn('id', $rows->pluck('invoice_id')->filter()->unique())->pluck('number', 'id');
        $codQ = CodCollection::where('merchant_id', Merchant::id($r))->whereHas('shipment', fn ($w) => $w->whereBetween('created_at', [$from, $to]));

        return response()->json([
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'total_xof' => (int) $rows->sum('price_xof'), 'count' => $rows->count(),
            'daily' => collect($daily)->map(fn ($v, $k) => ['day' => $k, 'amount_xof' => $v])->values(),
            'by_service' => $rows->groupBy('service')->map(fn ($g, $k) => ['service' => $k, 'amount_xof' => (int) $g->sum('price_xof'), 'count' => $g->count()])->sortByDesc('amount_xof')->values(),
            'by_member' => $rows->groupBy('created_by')->map(fn ($g, $k) => ['member' => $users[$k] ?? 'Compte supprimé', 'amount_xof' => (int) $g->sum('price_xof'), 'count' => $g->count()])->sortByDesc('amount_xof')->values(),
            'cod' => ['expected_xof' => (int) (clone $codQ)->sum('expected_xof'), 'collected_xof' => (int) (clone $codQ)->sum('collected_xof')],
            'transactions' => $rows->sortByDesc('created_at')->take(100)->map(fn ($s) => ['shipment' => $s->public_id, 'reference' => $s->reference, 'service' => $s->service, 'amount_xof' => (int) $s->price_xof,
                'at' => $s->created_at, 'billing_mode' => $s->billing_mode, 'invoice' => $inv[$s->invoice_id] ?? null, 'invoice_number' => $numbers[$s->invoice_id] ?? null])->values(),
        ]);
    }

    public function exportExpenses(Request $r)
    {
        [$from, $to] = $this->period($r);
        $rows = $this->spendQuery($r, $from, $to)->orderBy('created_at')->get();
        $users = User::whereIn('id', $rows->pluck('created_by')->filter()->unique())->pluck('name', 'id');
        $numbers = MerchantInvoice::whereIn('id', $rows->pluck('invoice_id')->filter()->unique())->pluck('number', 'id');
        Merchant::audit($r, 'expenses.exported', 'shipment', null, after: ['from' => $from->toDateString(), 'to' => $to->toDateString()]);

        return Platform::csv('depenses.csv', ['Date', 'Référence', 'Service', 'Montant XOF', 'Facturation', 'Facture', 'Créé par'],
            $rows->map(fn ($s) => [$s->created_at->toIso8601String(), $s->reference, $s->service, $s->price_xof, $s->billing_mode, $numbers[$s->invoice_id] ?? '', $users[$s->created_by] ?? '']));
    }

    // ---------- B16 facturation ----------
    public function billing(Request $r)
    {
        $o = Merchant::org($r);

        return response()->json(['data' => ['billing_name' => $o->billing_name ?: $o->name, 'billing_address' => $o->billing_address ?: $o->address, 'tax_id' => $o->tax_id, 'billing_email' => $o->billing_email ?: $o->contact_email,
            'billing_contact' => $o->billing_contact ?: $o->contact_name, 'billing_phone' => $o->billing_phone ?: $o->contact_phone, 'version' => $o->billing_version,
            'modes' => collect(AuthController::relations($o))->filter(fn ($c) => $c['terms'])->map(fn ($c) => ['carrier' => $c['name'], 'billing_mode' => $c['terms']['billing_mode'], 'credit_limit_xof' => $c['terms']['credit_limit_xof']])->values(),
            'online_payment' => MerchantShipping::onlinePaymentAvailable()]]);
    }

    public function updateBilling(Request $r)
    {
        $d = $r->validate(['billing_name' => 'required|string|max:160', 'billing_address' => 'required|string|max:255', 'tax_id' => 'nullable|string|max:60', 'billing_email' => 'required|email|max:190',
            'billing_contact' => 'required|string|max:120', 'billing_phone' => ['required', 'regex:/^\+225\d{10}$/'], 'version' => 'required|integer'], ['billing_phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.']);
        $o = DB::transaction(function () use ($r, $d) {
            $o = MerchantOrganization::whereKey(Merchant::id($r))->lockForUpdate()->first();
            if ((int) $o->billing_version !== (int) $d['version']) {
                throw DomainError::conflict('stale_version', 'Informations modifiées entre-temps : rechargez.');
            }
            $before = $o->only(['billing_name', 'billing_address', 'tax_id', 'billing_email', 'billing_contact', 'billing_phone']);
            $o->update(collect($d)->except('version')->all() + ['billing_version' => $o->billing_version + 1]);
            Merchant::audit($r, 'billing.updated', 'merchant', $o->public_id, $before, collect($d)->except('version')->all());

            return $o;
        });

        return response()->json(['data' => ['version' => $o->billing_version]]);
    }

    // ---------- B22 encaissements ----------
    private const COD_TABS = ['expected' => ['expected'], 'to_reconcile' => ['collected', 'remitted', 'discrepancy'], 'available' => ['reconciled'], 'paid' => ['settled']];

    public function cod(Request $r)
    {
        $mid = Merchant::id($r);
        $base = CodCollection::where('merchant_id', $mid);
        $q = (clone $base)->with('shipment:id,public_id,reference,recipient_name,company_id')
            ->when(self::COD_TABS[$r->query('tab')] ?? null, fn ($w, $st) => $w->whereIn('status', $st))
            ->when($r->query('q'), fn ($w, $t) => $w->whereHas('shipment', fn ($x) => $x->where('reference', 'like', "%$t%")))
            ->when($r->query('from'), fn ($w, $f) => $w->where('created_at', '>=', Carbon::parse($f)->startOfDay()))->when($r->query('to'), fn ($w, $t) => $w->where('created_at', '<=', Carbon::parse($t)->endOfDay()))
            ->latest('id');
        $p = $q->paginate(Platform::perPage($r));
        $fees = $this->feeMap($mid);
        $names = $this->companies();

        return response()->json(['kpis' => [
            'expected_xof' => (int) (clone $base)->where('status', 'expected')->sum('expected_xof'),
            'to_reconcile_xof' => (int) (clone $base)->whereIn('status', ['collected', 'remitted', 'discrepancy'])->sum('collected_xof'),
            'available_xof' => $this->available($mid), 'paid_xof' => (int) TenantPayoutLine::where(['beneficiary_type' => 'merchant', 'beneficiary_id' => $mid])->whereHas('payout', fn ($w) => $w->where('status', 'paid'))->sum('net_xof'),
        ], 'data' => collect($p->items())->map(fn ($c) => $this->codRow($c, $fees, $names)), 'meta' => ['page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'total' => $p->total()]]);
    }

    private function feeMap(int $mid): array
    {
        return MerchantRelation::where('merchant_id', $mid)->get()->mapWithKeys(fn ($rel) => [$rel->company_id => (int) MerchantTerms::where(['relation_id' => $rel->id, 'version' => $rel->current_terms_version])->value('cod_fee_bps')])->all();
    }

    private function codRow(CodCollection $c, array $fees, array $names): array
    {
        $base = (int) ($c->remitted_xof ?? $c->collected_xof ?? $c->expected_xof);
        $fee = intdiv($base * ($fees[$c->company_id] ?? 0), 10000);

        return ['id' => $c->public_id, 'shipment' => $c->shipment?->public_id, 'reference' => $c->shipment?->reference, 'recipient' => $c->shipment?->recipient_name, 'carrier' => $names[$c->company_id] ?? '—',
            'status' => $c->status, 'expected_xof' => (int) $c->expected_xof, 'collected_xof' => $c->collected_xof, 'fee_xof' => $fee, 'net_xof' => $base - $fee, 'created_at' => $c->created_at];
    }

    public function codShow(Request $r, string $id)
    {
        $c = CodCollection::where(['merchant_id' => Merchant::id($r), 'public_id' => $id])->with('shipment')->firstOrFail();
        $p = $c->payout_id ? TenantPayout::find($c->payout_id) : null;
        $tl = array_values(array_filter([
            ['label' => 'Encaissement attendu', 'at' => $c->created_at],
            $c->collected_at ? ['label' => 'Encaissé par le livreur ('.($c->method === 'cash' ? 'espèces' : 'mobile money').')', 'at' => $c->collected_at, 'amount_xof' => (int) $c->collected_xof] : null,
            $c->remitted_at ? ['label' => 'Remis au transporteur', 'at' => $c->remitted_at, 'amount_xof' => (int) $c->remitted_xof] : null,
            $c->reconciled_at ? ['label' => 'Rapproché : disponible', 'at' => $c->reconciled_at] : null,
            $p ? ['label' => 'Reversement '.$p->reference.' ('.$p->status.')', 'at' => $p->paid_at ?? $p->created_at] : null,
        ]));
        $gap = $c->collected_xof !== null && $c->remitted_xof !== null ? (int) $c->collected_xof - (int) $c->remitted_xof : null;

        return response()->json(['data' => $this->codRow($c, $this->feeMap(Merchant::id($r)), $this->companies()) + ['timeline' => $tl, 'gap_xof' => $gap, 'discrepancy' => $c->status === 'discrepancy' ? 'Écart en cours d\'analyse par le transporteur.' : null,
            'payout' => $p ? ['reference' => $p->reference, 'status' => $p->status] : null]]);
    }

    public function exportCod(Request $r)
    {
        $rows = CodCollection::where('merchant_id', Merchant::id($r))->with('shipment:id,reference')->orderBy('id')->get();
        Merchant::audit($r, 'cod.exported', 'cod', null, after: ['count' => $rows->count()]);

        return Platform::csv('encaissements.csv', ['Colis', 'Statut', 'Attendu XOF', 'Encaissé XOF', 'Remis XOF', 'Date'], $rows->map(fn ($c) => [$c->shipment?->reference, $c->status, $c->expected_xof, $c->collected_xof, $c->remitted_xof, $c->created_at->toIso8601String()]));
    }

    private function available(int $mid, ?int $cid = null): int
    {
        return (int) MerchantRelation::where('merchant_id', $mid)->when($cid, fn ($q) => $q->where('company_id', $cid))->get()->sum(fn ($rel) => -1 * Ledger::balance(TenantFinance::codAvailable($rel->company_id, $mid)));
    }

    // ---------- B23 fonds et reversements ----------
    public function payouts(Request $r)
    {
        $mid = Merchant::id($r);
        $names = $this->companies();
        $carriers = MerchantRelation::where('merchant_id', $mid)->get()->map(function ($rel) use ($mid, $names) {
            $t = MerchantTerms::where(['relation_id' => $rel->id, 'version' => $rel->current_terms_version])->first();
            $avail = -1 * Ledger::balance(TenantFinance::codAvailable($rel->company_id, $mid));
            $eligible = CodCollection::where(['company_id' => $rel->company_id, 'merchant_id' => $mid, 'status' => 'reconciled'])->whereNull('payout_id')->sum('remitted_xof');
            $fee = intdiv((int) $eligible * (int) ($t?->cod_fee_bps ?? 0), 10000);

            return ['id' => DeliveryCompany::whereKey($rel->company_id)->value('public_id'), 'name' => $names[$rel->company_id] ?? '—', 'available_xof' => $avail,
                'reserved_xof' => -1 * Ledger::balance(TenantFinance::codReserved($rel->company_id, $mid)), 'requestable_xof' => (int) $eligible, 'fee_xof' => $fee, 'net_xof' => (int) $eligible - $fee,
                'can_request' => $rel->status === 'approved' && (int) $eligible > 0, 'payout_frequency' => $t?->payout_frequency];
        })->values();
        $acc = TenantFinance::activeAccount('merchant', $mid);
        $lines = TenantPayoutLine::where(['beneficiary_type' => 'merchant', 'beneficiary_id' => $mid])->with('payout')->latest('id')->limit(50)->get();

        return response()->json([
            'kpis' => ['available_xof' => (int) $carriers->sum('available_xof'), 'reserved_xof' => (int) $carriers->sum('reserved_xof'),
                'pending_xof' => (int) CodCollection::where('merchant_id', $mid)->whereIn('status', ['collected', 'remitted', 'discrepancy'])->sum('collected_xof'),
                'paid_xof' => (int) $lines->filter(fn ($l) => $l->payout?->status === 'paid')->sum('net_xof')],
            'carriers' => $carriers,
            'account' => $acc ? ['method' => $acc->method, 'masked' => $acc->masked, 'verified' => (bool) $acc->verified_at, 'created_at' => $acc->created_at] : null,
            'data' => $lines->map(fn ($l) => ['id' => $l->payout->public_id, 'reference' => $l->payout->reference, 'carrier' => $names[$l->payout->company_id] ?? '—', 'status' => $l->payout->status,
                'gross_xof' => (int) $l->gross_xof, 'fees_xof' => (int) $l->fees_xof, 'net_xof' => (int) $l->net_xof, 'items' => $l->items, 'beneficiary' => $l->beneficiary_masked,
                'paid_at' => $l->payout->paid_at, 'reference_paid' => $l->payout->status === 'paid' ? $l->payout->proof_reference : null, 'reason' => $l->payout->reject_reason, 'created_at' => $l->payout->created_at]),
        ]);
    }

    public function requestPayout(Request $r)
    {
        $d = $r->validate(['carrier' => 'required|uuid', 'confirm' => 'accepted']);
        $mid = Merchant::id($r);
        $cid = DeliveryCompany::where('public_id', $d['carrier'])->value('id') ?? throw new DomainError('not_found', 'Ressource introuvable.', 404);
        $ids = CodCollection::where(['company_id' => $cid, 'merchant_id' => $mid, 'status' => 'reconciled'])->whereNull('payout_id')->pluck('public_id')->all();
        if (! $ids) {
            throw DomainError::rule('insufficient_funds', 'Aucun fonds rapproché disponible auprès de ce transporteur.');
        }
        $p = TenantFinance::prepareMerchantBatch($cid, Merchant::org($r)->public_id, $ids, $r->user());
        Tenant::notify($cid, 'payouts.approve', 'payout', 'Demande de reversement '.$p->reference.' de '.Merchant::org($r)->name, '/pro/reversements-commercants', 'payout-req:'.$p->id);
        Platform::emit('payout.updated', 'payout', $p->public_id, $cid);
        Merchant::audit($r, 'payout.requested', 'payout', $p->reference, after: ['gross_xof' => $p->gross_xof, 'net_xof' => $p->net_xof], companyId: $cid);

        return response()->json(['data' => ['id' => $p->public_id, 'reference' => $p->reference, 'gross_xof' => (int) $p->gross_xof, 'fees_xof' => (int) $p->fees_xof, 'net_xof' => (int) $p->net_xof, 'status' => $p->status]], 201);
    }

    public function payoutReceipt(Request $r, string $id)
    {
        $mid = Merchant::id($r);
        $p = TenantPayout::where(['public_id' => $id, 'kind' => 'merchant', 'status' => 'paid'])->firstOrFail();
        $l = TenantPayoutLine::where(['payout_id' => $p->id, 'beneficiary_type' => 'merchant', 'beneficiary_id' => $mid])->firstOrFail();

        return PdfDoc::download('pdf.payout-receipt', ['p' => $p, 'l' => $l, 'org' => Merchant::org($r), 'carrier' => DeliveryCompany::find($p->company_id)], 'recu-'.$p->reference.'.pdf');
    }

    public function accountCode(Request $r)
    {
        return response()->json(['code' => Otp::send($r->user(), 'payout_account')]);
    }

    /** Changement de bénéficiaire : code à usage unique, ancien compte désactivé, vérification par le transporteur avant tout versement. */
    public function saveAccount(Request $r)
    {
        $d = $r->validate(['method' => 'required|in:orange_money,mtn_momo,moov_money,wave,bank', 'holder' => 'required|string|max:120',
            'account' => ['required', 'string', 'max:60', $r->input('method') === 'bank' ? 'regex:/^[A-Z0-9 ]{10,40}$/' : 'regex:/^\+225\d{10}$/'], 'code' => 'required|digits:6'],
            ['account.regex' => $r->input('method') === 'bank' ? 'RIB/IBAN : lettres majuscules et chiffres.' : 'Numéro attendu : +225 suivi de 10 chiffres.']);
        Otp::check($r->user(), 'payout_account', $d['code']);
        $mid = Merchant::id($r);
        $masked = Platform::mask(str_replace(' ', '', $d['account'])).' · '.$d['holder'];
        DB::transaction(function () use ($mid, $d, $masked) {
            PayoutAccount::where(['owner_type' => 'merchant', 'owner_id' => $mid, 'active' => true])->update(['active' => false]);
            PayoutAccount::create(['owner_type' => 'merchant', 'owner_id' => $mid, 'method' => $d['method'], 'account_encrypted' => json_encode(['holder' => $d['holder'], 'account' => $d['account']]), 'masked' => $masked, 'active' => true]);
        });
        foreach (MerchantRelation::where(['merchant_id' => $mid, 'status' => 'approved'])->get() as $rel) {
            Tenant::notify($rel->company_id, 'merchants.approve', 'merchant', 'Compte de versement modifié par '.Merchant::org($r)->name.' : à vérifier', '/pro/commercants/'.$rel->public_id, 'acc:'.$mid.':'.now()->timestamp);
        }
        Merchant::audit($r, 'payout_account.changed', 'merchant', Merchant::org($r)->public_id, after: ['method' => $d['method'], 'masked' => $masked]);

        return response()->json(['data' => ['method' => $d['method'], 'masked' => $masked, 'verified' => false]]);
    }
}
