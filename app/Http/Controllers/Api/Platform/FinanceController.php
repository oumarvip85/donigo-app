<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\DeliveryCompany;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\PayoutBatch;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\ReconciliationRecord;
use App\Support\DomainError;
use App\Support\Ledger;
use App\Support\Platform;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** S05, S06, S20, S21, S25 — offres, factures, reversements, rapprochement. */
class FinanceController extends Controller
{
    // ---------------- S05 / S20 : offres versionnées ----------------

    public function plans(Request $r)
    {
        $plans = Plan::with('current')->when(! $r->boolean('archived'), fn ($q) => $q->whereNull('archived_at'))->orderBy('name')->get();
        $counts = DB::table('delivery_companies')->join('plan_versions', 'plan_versions.id', '=', 'delivery_companies.plan_version_id')
            ->whereIn('delivery_companies.status', ['approved', 'suspended'])->select('plan_versions.plan_id', DB::raw('count(*) n'))->groupBy('plan_versions.plan_id')->pluck('n', 'plan_id');

        return response()->json(['data' => $plans->map(fn ($p) => $this->plan($p, (int) ($counts[$p->id] ?? 0)))]);
    }

    public function showPlan(Plan $plan)
    {
        $plan->load('current');

        return response()->json(['data' => $this->plan($plan, 0) + ['versions' => $plan->versions()->orderByDesc('version')->get(['version', 'price_xof', 'commission_bps', 'period', 'created_at'])]]);
    }

    public function savePlan(Request $r, ?Plan $plan = null)
    {
        $d = $r->validate([
            'name' => 'required|string|max:80',
            'description' => 'nullable|string|max:1000',
            'price_xof' => 'required|integer|min:0|max:100000000',
            'period' => 'required|in:monthly,quarterly,yearly',
            'commission_pct' => 'required|numeric|min:0|max:50',
            'limits' => 'nullable|array',
            'limits.max_couriers' => 'nullable|integer|min:1',
            'limits.max_shipments_month' => 'nullable|integer|min:1',
            'features' => 'nullable|array|max:20',
            'features.*' => 'string|max:120',
            'visible' => 'boolean',
        ]);
        if ($plan?->archived_at) {
            throw DomainError::rule('archived', 'Une offre archivée ne peut plus être modifiée.');
        }
        $isNew = ! $plan;
        $plan = DB::transaction(function () use ($d, $plan, $r, $isNew) {
            $plan ??= Plan::create(['name' => $d['name'], 'description' => $d['description'] ?? null, 'current_version' => 0]);
            $plan = Plan::lockForUpdate()->find($plan->id);
            $v = $plan->current_version + 1;
            PlanVersion::create([
                'plan_id' => $plan->id, 'version' => $v, 'name' => $d['name'], 'description' => $d['description'] ?? null,
                'price_xof' => (int) $d['price_xof'], 'period' => $d['period'], 'commission_bps' => (int) round($d['commission_pct'] * 100),
                'limits' => $d['limits'] ?? [], 'features' => $d['features'] ?? [], 'visible' => $d['visible'] ?? true, 'created_by' => $r->user()->id,
            ]);
            $plan->update(['name' => $d['name'], 'description' => $d['description'] ?? null, 'current_version' => $v]);
            Platform::audit($r->user(), $isNew ? 'plan.created' : 'plan.versioned', 'plan', $plan->public_id, after: $d + ['version' => $v]);
            Platform::emit('plan.published', 'plan', $plan->public_id, null, ['version' => $v]);

            return $plan;
        });

        return response()->json(['data' => $this->plan($plan->fresh('current'), 0)], $isNew ? 201 : 200);
    }

    public function archivePlan(Request $r, Plan $plan)
    {
        $r->validate(['confirm' => 'accepted']);
        if ($plan->archived_at) {
            throw DomainError::conflict('already_archived', 'Offre déjà archivée.');
        }
        $plan->update(['archived_at' => now()]);
        Platform::audit($r->user(), 'plan.archived', 'plan', $plan->public_id);

        return response()->json(['ok' => true]);
    }

    public function invoices(Request $r)
    {
        $q = Invoice::with('company:id,public_id,trade_name')
            ->when($r->status, fn ($q, $s) => $q->where('status', $s))
            ->when($r->company, fn ($q, $c) => $q->whereHas('company', fn ($w) => $w->where('public_id', $c)));
        if ($r->query('format') === 'csv') {
            abort_unless($r->user()->hasPlatformPermission('exports.create'), 403);

            return Platform::csv('factures.csv', ['Numéro', 'Partenaire', 'Début', 'Fin', 'Montant XOF', 'Statut', 'Échéance'],
                $q->orderByDesc('id')->cursor()->map(fn ($i) => [$i->number, $i->company->trade_name, $i->period_start->toDateString(), $i->period_end->toDateString(), $i->amount_xof, $i->status, $i->due_on->toDateString()]));
        }
        $p = $q->orderByDesc('id')->paginate(Platform::perPage($r));

        return response()->json(['data' => collect($p->items())->map(fn ($i) => [
            'id' => $i->public_id, 'number' => $i->number, 'company' => $i->company->trade_name, 'period_start' => $i->period_start->toDateString(),
            'period_end' => $i->period_end->toDateString(), 'amount_xof' => $i->amount_xof, 'status' => $i->status, 'due_on' => $i->due_on->toDateString(), 'lines' => $i->lines,
        ]), 'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()]]);
    }

    // ---------------- S06 / S21 : reversements partenaires ----------------

    public function payouts(Request $r)
    {
        $q = PayoutBatch::with('company:id,public_id,trade_name')
            ->when($r->status, fn ($q, $s) => $q->whereIn('status', (array) $s))
            ->when($r->company, fn ($q, $c) => $q->whereHas('company', fn ($w) => $w->where('public_id', $c)));
        if ($r->query('format') === 'csv') {
            abort_unless($r->user()->hasPlatformPermission('exports.create'), 403);

            return Platform::csv('reversements.csv', ['Lot', 'Partenaire', 'Début', 'Fin', 'Brut', 'Commission', 'Net', 'Transactions', 'État'],
                $q->orderByDesc('id')->cursor()->map(fn ($b) => [$b->reference, $b->company->trade_name, $b->period_start->toDateString(), $b->period_end->toDateString(), $b->gross_xof, $b->commission_xof, $b->net_xof, $b->tx_count, $b->status]));
        }
        $p = $q->orderByDesc('id')->paginate(Platform::perPage($r));
        $eligible = DeliveryCompany::whereIn('status', ['approved', 'suspended'])->get()->map(fn ($c) => ['id' => $c->public_id, 'name' => $c->trade_name, 'available_xof' => Ledger::companyAvailable($c->id), 'blocked_by_discrepancy' => $this->hasDiscrepancy($c->id)])->filter(fn ($c) => $c['available_xof'] > 0)->values();

        return response()->json([
            'kpis' => [
                'due_xof' => (int) $eligible->sum('available_xof'),
                'in_progress_xof' => (int) PayoutBatch::whereIn('status', ['prepared', 'approved', 'processing'])->sum('net_xof'),
                'paid_xof' => (int) PayoutBatch::where('status', 'paid')->sum('net_xof'),
                'commission_total_xof' => -1 * Ledger::balance('platform:commission'),
            ],
            'eligible' => $eligible,
            'data' => collect($p->items())->map(fn ($b) => $this->batch($b)),
            'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()],
        ]);
    }

    /** Préparation : réserve atomiquement le solde disponible ; un second appel concurrent ne réserve pas deux fois. */
    public function preparePayout(Request $r)
    {
        $d = $r->validate(['company_id' => 'required|string', 'amount_xof' => 'required|integer|min:1', 'period_start' => 'required|date', 'period_end' => 'required|date|after_or_equal:period_start']);
        $company = DeliveryCompany::where('public_id', $d['company_id'])->firstOrFail();
        if ($this->hasDiscrepancy($company->id)) {
            throw DomainError::rule('discrepancy_open', 'Un écart de rapprochement non résolu bloque le reversement de ce partenaire.');
        }
        $batch = DB::transaction(function () use ($company, $d, $r) {
            DeliveryCompany::whereKey($company->id)->lockForUpdate()->first();
            $available = Ledger::companyAvailable($company->id);
            if ($d['amount_xof'] > $available) {
                throw DomainError::conflict('insufficient_balance', 'Montant supérieur au solde disponible ('.number_format($available, 0, ',', ' ').' F CFA).');
            }
            $min = (int) Settings::get('finance')['payout_min_xof'];
            if ($d['amount_xof'] < $min) {
                throw DomainError::rule('below_minimum', 'Montant inférieur au minimum de reversement configuré.');
            }
            $ref = Platform::reference('RVP', 'payout_batches');
            $gross = (int) $d['amount_xof'];
            $txCount = (int) DB::table('ledger_postings')->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_postings.account_id')->where('ledger_accounts.code', "company:{$company->id}:payable")->where('amount', '<', 0)->count();
            $b = PayoutBatch::create([
                'reference' => $ref, 'company_id' => $company->id, 'period_start' => $d['period_start'], 'period_end' => $d['period_end'],
                'gross_xof' => $gross, 'commission_xof' => 0, 'net_xof' => $gross, 'tx_count' => $txCount, 'status' => 'prepared',
                'beneficiary_masked' => Platform::mask($company->contact_phone), 'prepared_by' => $r->user()->id,
            ]);
            Ledger::post('payout_reserve', $ref, 'payout_reserve:'.$b->id, [[Ledger::companyPayable($company->id), $gross], [Ledger::companyReserved($company->id), -$gross]], $company->id, $r->user(), 'Réservation pour lot '.$ref);
            Platform::audit($r->user(), 'payout.prepared', 'payout_batch', $b->public_id, after: ['amount' => $gross, 'reference' => $ref], companyId: $company->id);
            Platform::emit('payout.updated', 'payout_batch', $b->public_id, $company->id, ['status' => 'prepared']);

            return $b;
        });

        return response()->json(['data' => $this->batch($batch->load('company'))], 201);
    }

    public function showPayout(PayoutBatch $batch)
    {
        $batch->load('company');
        $entries = LedgerEntry::where('reference', $batch->reference)->with('postings.account')->orderBy('id')->get();

        return response()->json(['data' => $this->batch($batch) + [
            'prepared_by' => optional(\App\Models\User::find($batch->prepared_by))->name,
            'approved_by' => optional(\App\Models\User::find($batch->approved_by))->name,
            'confirmed_by' => optional(\App\Models\User::find($batch->confirmed_by))->name,
            'proof_reference' => $batch->proof_reference, 'cancel_reason' => $batch->cancel_reason,
            'anomalies' => $this->hasDiscrepancy($batch->company_id) ? ['Écart de rapprochement ouvert pour ce partenaire.'] : [],
            'entries' => $entries->map(fn ($e) => ['type' => $e->type, 'memo' => $e->memo, 'at' => $e->occurred_at, 'postings' => $e->postings->map(fn ($p) => ['account' => $p->account->code, 'amount' => (int) $p->amount])]),
            'journal' => \App\Models\AuditLog::where('object_type', 'payout_batch')->where('object_id', $batch->public_id)->orderBy('id')->get(['action', 'actor_label', 'reason', 'created_at']),
        ]]);
    }

    public function approvePayout(Request $r, PayoutBatch $batch)
    {
        return $this->batchTransition($r, $batch, 'prepared', 'approved', function ($b) use ($r) {
            if ($b->prepared_by === $r->user()->id) {
                throw DomainError::forbidden('four_eyes', 'Le préparateur ne peut pas valider son propre lot.');
            }
            if ($this->hasDiscrepancy($b->company_id)) {
                throw DomainError::rule('discrepancy_open', 'Écart de rapprochement ouvert : validation impossible.');
            }
            $b->approved_by = $r->user()->id;
            $b->approved_at = now();
        });
    }

    public function cancelPayout(Request $r, PayoutBatch $batch)
    {
        $r->validate(['reason' => 'required|string|min:5|max:1000']);
        if (! in_array($batch->status, ['prepared', 'approved'], true)) {
            throw DomainError::conflict('invalid_state', 'Un lot en cours de traitement ou versé ne peut pas être annulé.');
        }

        return $this->batchTransition($r, $batch, $batch->status, 'cancelled', function ($b) use ($r) {
            $b->cancel_reason = $r->reason;
            Ledger::post('payout_release', $b->reference, 'payout_release:'.$b->id, [[Ledger::companyReserved($b->company_id), $b->net_xof], [Ledger::companyPayable($b->company_id), -$b->net_xof]], $b->company_id, $r->user(), 'Libération lot annulé '.$b->reference);
        }, $r->reason);
    }

    /** Confirmation du traitement : uniquement avec une référence de preuve réelle, par une personne distincte du préparateur. */
    public function confirmPayout(Request $r, PayoutBatch $batch)
    {
        $d = $r->validate(['proof_reference' => 'required|string|min:4|max:120', 'proof_verified' => 'accepted']);

        return $this->batchTransition($r, $batch, 'approved', 'paid', function ($b) use ($r, $d) {
            if ($b->prepared_by === $r->user()->id) {
                throw DomainError::forbidden('four_eyes', 'Le préparateur ne peut pas confirmer son propre lot.');
            }
            if (PayoutBatch::where('proof_reference', $d['proof_reference'])->where('id', '!=', $b->id)->exists()) {
                throw DomainError::conflict('proof_reused', 'Cette référence de paiement est déjà rattachée à un autre lot.');
            }
            $b->proof_reference = $d['proof_reference'];
            $b->confirmed_by = $r->user()->id;
            $b->paid_at = now();
            Ledger::post('payout_paid', $b->reference, 'payout_paid:'.$b->id, [[Ledger::companyReserved($b->company_id), $b->net_xof], [Ledger::platformCash(), -$b->net_xof]], $b->company_id, $r->user(), 'Versement '.$b->reference.' preuve '.$d['proof_reference']);
            ReconciliationRecord::firstOrCreate(['kind' => 'payout', 'reference' => $b->reference], [
                'company_id' => $b->company_id, 'beneficiary_masked' => $b->beneficiary_masked, 'gross_xof' => $b->gross_xof, 'fee_xof' => 0, 'net_xof' => $b->net_xof,
                'provider_reference' => $d['proof_reference'], 'status' => 'pending',
            ]);
        });
    }

    public function payoutCsv(Request $r, PayoutBatch $batch)
    {
        abort_unless($r->user()->hasPlatformPermission('exports.create'), 403);
        $batch->load('company');
        Platform::audit($r->user(), 'payout.exported', 'payout_batch', $batch->public_id, companyId: $batch->company_id);

        return Platform::csv('lot-'.$batch->reference.'.csv', ['Lot', 'Bénéficiaire', 'Moyen (masqué)', 'Brut', 'Commission', 'Net', 'État'],
            [[$batch->reference, $batch->company->trade_name, $batch->beneficiary_masked, $batch->gross_xof, $batch->commission_xof, $batch->net_xof, $batch->status]]);
    }

    // ---------------- S25 : rapprochement ----------------

    public function reconciliation(Request $r)
    {
        $tab = $r->query('tab', 'transactions');
        $kinds = ['transactions' => ['transport_fee', 'payout'], 'commissions' => ['commission'], 'cod' => ['cod'], 'reconciliation' => null][$tab] ?? null;
        $q = ReconciliationRecord::with('company:id,public_id,trade_name')
            ->when($kinds, fn ($q) => $q->whereIn('kind', $kinds))
            ->when($tab === 'reconciliation', fn ($q) => $q->where('status', '!=', 'reconciled'))
            ->when($r->status, fn ($q, $s) => $q->where('status', $s))
            ->when($r->company, fn ($q, $c) => $q->whereHas('company', fn ($w) => $w->where('public_id', $c)))
            ->when($r->from, fn ($q, $f) => $q->where('created_at', '>=', $f))
            ->when($r->to, fn ($q, $t) => $q->where('created_at', '<=', \Carbon\Carbon::parse($t)->endOfDay()));
        if ($r->query('format') === 'csv') {
            abort_unless($r->user()->hasPlatformPermission('exports.create'), 403);

            return Platform::csv('rapprochement.csv', ['Référence', 'Type', 'Partenaire', 'Bénéficiaire', 'Brut', 'Frais', 'Net', 'Reçu', 'Écart', 'Statut', 'Réf. fournisseur'],
                $q->orderByDesc('id')->cursor()->map(fn ($x) => [$x->reference, $x->kind, $x->company?->trade_name, $x->beneficiary_masked, $x->gross_xof, $x->fee_xof, $x->net_xof, $x->received_xof, $x->received_xof === null ? '' : $x->received_xof - $x->net_xof, $x->status, $x->provider_reference]));
        }
        $p = $q->orderByDesc('id')->paginate(Platform::perPage($r));

        return response()->json([
            'kpis' => [
                'transport_fees_xof' => (int) ReconciliationRecord::where('kind', 'transport_fee')->sum('gross_xof'),
                'commissions_xof' => -1 * Ledger::balance('platform:commission'),
                'third_party_funds_xof' => (int) DB::table('ledger_postings')->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_postings.account_id')->where('ledger_accounts.kind', 'payable')->sum('amount') * -1,
                'discrepancies' => ReconciliationRecord::where('status', 'discrepancy')->count(),
            ],
            'data' => collect($p->items())->map(fn ($x) => $this->rec($x)),
            'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()],
        ]);
    }

    public function showReconciliation(ReconciliationRecord $record)
    {
        $record->load('company');
        $entries = LedgerEntry::where('reference', $record->reference)->with('postings.account')->get();

        return response()->json(['data' => $this->rec($record) + ['note' => $record->note,
            'entries' => $entries->map(fn ($e) => ['type' => $e->type, 'memo' => $e->memo, 'at' => $e->occurred_at, 'postings' => $e->postings->map(fn ($p) => ['account' => $p->account->code, 'amount' => (int) $p->amount])]),
            'journal' => \App\Models\AuditLog::where('object_type', 'reconciliation')->where('object_id', $record->public_id)->orderBy('id')->get(['action', 'actor_label', 'reason', 'created_at'])]]);
    }

    public function reconcile(Request $r, ReconciliationRecord $record)
    {
        $d = $r->validate(['received_xof' => 'required|integer|min:0', 'provider_reference' => 'required|string|max:120']);

        return DB::transaction(function () use ($r, $record, $d) {
            $x = ReconciliationRecord::lockForUpdate()->find($record->id);
            if ($x->status === 'reconciled') {
                throw DomainError::conflict('already_reconciled', 'Déjà rapproché.');
            }
            $diff = (int) $d['received_xof'] - (int) $x->net_xof;
            $x->fill(['received_xof' => $d['received_xof'], 'provider_reference' => $d['provider_reference'], 'status' => $diff === 0 ? 'reconciled' : 'discrepancy',
                'resolved_by' => $diff === 0 ? $r->user()->id : null, 'resolved_at' => $diff === 0 ? now() : null,
                'note' => $diff === 0 ? $x->note : trim(($x->note ? $x->note."\n" : '').'Écart constaté : '.$diff.' F CFA')]);
            $x->save();
            Platform::audit($r->user(), $diff === 0 ? 'reconciliation.matched' : 'reconciliation.discrepancy', 'reconciliation', $x->public_id, after: ['received' => $d['received_xof'], 'diff' => $diff], companyId: $x->company_id);

            return response()->json(['data' => $this->rec($x->load('company'))]);
        });
    }

    public function flag(Request $r, ReconciliationRecord $record)
    {
        $d = $r->validate(['note' => 'required|string|min:5|max:2000']);
        $record->update(['status' => 'discrepancy', 'note' => trim(($record->note ? $record->note."\n" : '').$d['note'])]);
        Platform::audit($r->user(), 'reconciliation.flagged', 'reconciliation', $record->public_id, reason: $d['note'], companyId: $record->company_id);

        return response()->json(['data' => $this->rec($record->load('company'))]);
    }

    // ------------------------------------------------------------------

    private function batchTransition(Request $r, PayoutBatch $batch, string $from, string $to, callable $mutate, ?string $reason = null)
    {
        return DB::transaction(function () use ($r, $batch, $from, $to, $mutate, $reason) {
            $b = PayoutBatch::lockForUpdate()->find($batch->id);
            if ($b->status !== $from) {
                throw DomainError::conflict('invalid_state', 'Le lot est dans l\'état « '.$b->status.' » : action impossible.');
            }
            $mutate($b);
            $b->status = $to;
            $b->save();
            Platform::audit($r->user(), 'payout.'.$to, 'payout_batch', $b->public_id, ['status' => $from], ['status' => $to], $reason, $b->company_id);
            Platform::emit('payout.updated', 'payout_batch', $b->public_id, $b->company_id, ['status' => $to]);

            return response()->json(['data' => $this->batch($b->load('company'))]);
        });
    }

    private function hasDiscrepancy(int $companyId): bool
    {
        return ReconciliationRecord::where('company_id', $companyId)->where('status', 'discrepancy')->exists();
    }

    private function plan(Plan $p, int $partners): array
    {
        $v = $p->current;

        return ['id' => $p->public_id, 'name' => $p->name, 'description' => $p->description, 'version' => $v?->version, 'price_xof' => $v?->price_xof, 'period' => $v?->period,
            'commission_pct' => $v ? $v->commission_bps / 100 : null, 'limits' => $v?->limits ?? [], 'features' => $v?->features ?? [], 'visible' => (bool) $v?->visible,
            'archived' => (bool) $p->archived_at, 'partners' => $partners];
    }

    private function batch(PayoutBatch $b): array
    {
        return ['id' => $b->public_id, 'reference' => $b->reference, 'company' => $b->company?->trade_name, 'company_id' => $b->company?->public_id,
            'period_start' => $b->period_start->toDateString(), 'period_end' => $b->period_end->toDateString(), 'gross_xof' => $b->gross_xof,
            'commission_xof' => $b->commission_xof, 'net_xof' => $b->net_xof, 'tx_count' => $b->tx_count, 'status' => $b->status,
            'beneficiary_masked' => $b->beneficiary_masked, 'created_at' => $b->created_at, 'paid_at' => $b->paid_at];
    }

    private function rec(ReconciliationRecord $x): array
    {
        return ['id' => $x->public_id, 'reference' => $x->reference, 'kind' => $x->kind, 'company' => $x->company?->trade_name, 'beneficiary_masked' => $x->beneficiary_masked,
            'gross_xof' => $x->gross_xof, 'fee_xof' => $x->fee_xof, 'net_xof' => $x->net_xof, 'received_xof' => $x->received_xof,
            'diff_xof' => $x->received_xof === null ? null : $x->received_xof - $x->net_xof, 'status' => $x->status, 'provider_reference' => $x->provider_reference, 'created_at' => $x->created_at];
    }
}
