<?php

namespace App\Domain;

use App\Models\CodCollection;
use App\Models\CourierProfile;
use App\Models\LedgerEntry;
use App\Models\MerchantOrganization;
use App\Models\MerchantRelation;
use App\Models\MerchantTerms;
use App\Models\PayoutAccount;
use App\Models\Refund;
use App\Models\Shipment;
use App\Models\TenantPayout;
use App\Models\TenantPayoutLine;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Ledger;
use App\Support\Merchant;
use App\Support\Platform;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Finance tenant : COD (dette marchande distincte des frais de transport), reversements livreurs/commerçants,
 * remboursements. Préparateur ≠ approbateur ; « versé » uniquement avec référence de paiement vérifiée.
 */
class TenantFinance
{
    // ---------- Comptes ----------
    public static function codPending(int $cid, int $mid)
    {
        return Ledger::account("company:$cid:merchant:$mid:cod_pending", 'payable', 'merchant', $mid);
    }

    public static function codAvailable(int $cid, int $mid)
    {
        return Ledger::account("company:$cid:merchant:$mid:cod_available", 'payable', 'merchant', $mid);
    }

    public static function codReserved(int $cid, int $mid)
    {
        return Ledger::account("company:$cid:merchant:$mid:cod_reserved", 'payable', 'merchant', $mid);
    }

    public static function codCash(int $cid)
    {
        return Ledger::account("company:$cid:cod_cash", 'cash', 'company', $cid);
    }

    public static function cash(int $cid)
    {
        return Ledger::account("company:$cid:cash", 'cash', 'company', $cid);
    }

    public static function courierHeld(int $c)
    {
        return Ledger::account("courier:$c:cod_held", 'receivable', 'courier', $c);
    }

    public static function courierPayable(int $c)
    {
        return Ledger::account("courier:$c:payable", 'payable', 'courier', $c);
    }

    public static function courierReserved(int $c)
    {
        return Ledger::account("courier:$c:reserved", 'payable', 'courier', $c);
    }

    public static function courierDue(int $courierId): int
    {
        return -1 * Ledger::balance("courier:$courierId:payable");
    }

    // ---------- COD (D32) ----------
    /** Remise des espèces/Mobile Money par le livreur à l'entreprise. N'est pas un versement au commerçant. */
    public static function remit(CodCollection $cod, User $by, int $amount, string $reference, ?string $receiptPath): CodCollection
    {
        return DB::transaction(function () use ($cod, $by, $amount, $reference, $receiptPath) {
            $cod = CodCollection::whereKey($cod->id)->lockForUpdate()->first();
            if ($cod->status !== 'collected') {
                throw DomainError::conflict('cod_state', 'Remise possible uniquement pour un encaissement enregistré non remis.');
            }
            if ($amount < 0 || $amount > (int) $cod->collected_xof) {
                throw DomainError::rule('amount_invalid', 'Montant remis invalide (supérieur à l\'encaissé).');
            }
            if (CodCollection::where('company_id', $cod->company_id)->where('remit_reference', $reference)->exists()) {
                throw DomainError::conflict('duplicate_reference', 'Référence de remise déjà utilisée.');
            }
            $cod->update(['remitted_xof' => $amount, 'remit_reference' => $reference, 'receipt_path' => $receiptPath, 'remitted_at' => now(), 'status' => 'remitted']);
            if ($amount > 0) {
                Ledger::post('cod_remitted', $cod->shipment->reference ?? $reference, 'cod_remitted:'.$cod->id, [
                    [self::codCash($cod->company_id), $amount],
                    [self::courierHeld($cod->courier_id), -$amount],
                ], $cod->company_id, $by, 'Remise COD réf. '.$reference);
            }

            return $cod;
        });
    }

    /** Rapprochement : montant remis = encaissé, ou écart documenté (dette livreur conservée). */
    public static function reconcile(CodCollection $cod, User $by, ?string $note): CodCollection
    {
        return DB::transaction(function () use ($cod, $by, $note) {
            $cod = CodCollection::whereKey($cod->id)->lockForUpdate()->first();
            if (! in_array($cod->status, ['remitted', 'discrepancy'], true)) {
                throw DomainError::conflict('cod_state', 'Rapprochement possible uniquement après remise.');
            }
            $gap = (int) $cod->collected_xof - (int) $cod->remitted_xof;
            if ($gap !== 0 && (! $note || mb_strlen(trim($note)) < 10)) {
                throw DomainError::rule('note_required', 'Écart de '.$gap.' F CFA : justification obligatoire.');
            }
            $amt = (int) $cod->remitted_xof;
            if ($amt > 0) {
                Ledger::post('cod_reconciled', 'COD-'.$cod->id, 'cod_reconciled:'.$cod->id, [
                    [self::codPending($cod->company_id, $cod->merchant_id), $amt],
                    [self::codAvailable($cod->company_id, $cod->merchant_id), -$amt],
                ], $cod->company_id, $by, 'COD rapproché');
            }
            $cod->update(['status' => 'reconciled', 'reconciled_by' => $by->id, 'reconciled_at' => now(), 'discrepancy_note' => $gap ? $note : $cod->discrepancy_note]);
            Shipment::whereKey($cod->shipment_id)->update(['cod_status' => 'reconciled']);
            Platform::emit('cod.reconciled', 'cod', $cod->public_id, $cod->company_id);
            Merchant::notify((int) $cod->merchant_id, 'cod.read', 'cod', 'Encaissement rapproché : '.$amt.' F CFA disponibles', '/encaissements', 'cod-rec:'.$cod->id);

            return $cod;
        });
    }

    public static function flag(CodCollection $cod, string $note): CodCollection
    {
        if (! in_array($cod->status, ['collected', 'remitted'], true)) {
            throw DomainError::conflict('cod_state', 'Signalement impossible dans cet état.');
        }
        $cod->update(['status' => 'discrepancy', 'discrepancy_note' => $note]);

        return $cod;
    }

    // ---------- Reversements (D21 livreurs, D33 commerçants) ----------
    public static function activeAccount(string $type, int $id): ?PayoutAccount
    {
        return PayoutAccount::where(['owner_type' => $type, 'owner_id' => $id, 'active' => true])->latest('id')->first();
    }

    /** @param array<int,string> $courierPublicIds */
    public static function prepareCourierBatch(int $cid, array $courierPublicIds, User $by): TenantPayout
    {
        return DB::transaction(function () use ($cid, $courierPublicIds, $by) {
            $couriers = CourierProfile::where('company_id', $cid)->whereIn('public_id', $courierPublicIds)->lockForUpdate()->get();
            if ($couriers->count() !== count(array_unique($courierPublicIds)) || $couriers->isEmpty()) {
                throw DomainError::rule('invalid_selection', 'Sélection invalide.');
            }
            $lines = [];
            foreach ($couriers as $c) {
                $due = self::courierDue($c->id);
                if ($due <= 0) {
                    throw DomainError::rule('nothing_due', 'Aucun montant dû à '.($c->user?->name ?? 'ce livreur').'.');
                }
                $acc = self::activeAccount('courier', $c->id);
                if (! $acc || ! $acc->verified_at) {
                    throw DomainError::rule('account_missing', 'Compte de versement vérifié manquant pour '.($c->user?->name ?? 'ce livreur').'.');
                }
                $lines[] = [$c, $acc, $due];
            }
            $gross = array_sum(array_column($lines, 2));
            $p = TenantPayout::create(['reference' => Platform::reference('RVL', 'tenant_payouts'), 'company_id' => $cid, 'kind' => 'courier', 'gross_xof' => $gross, 'fees_xof' => 0, 'net_xof' => $gross, 'status' => 'prepared', 'prepared_by' => $by->id]);
            foreach ($lines as [$c, $acc, $due]) {
                TenantPayoutLine::create(['payout_id' => $p->id, 'beneficiary_type' => 'courier', 'beneficiary_id' => $c->id, 'payout_account_id' => $acc->id, 'beneficiary_masked' => $acc->masked, 'gross_xof' => $due, 'fees_xof' => 0, 'net_xof' => $due]);
                Ledger::post('payout_reserve', $p->reference, 'payout_reserve:'.$p->id.':'.$c->id, [[self::courierPayable($c->id), $due], [self::courierReserved($c->id), -$due]], $cid, $by, 'Réservation lot '.$p->reference);
            }

            return $p;
        });
    }

    /** @param array<int,string> $codPublicIds */
    public static function prepareMerchantBatch(int $cid, string $merchantPublicId, array $codPublicIds, User $by): TenantPayout
    {
        return DB::transaction(function () use ($cid, $merchantPublicId, $codPublicIds, $by) {
            $m = MerchantOrganization::where('public_id', $merchantPublicId)->firstOrFail();
            $rel = MerchantRelation::where(['company_id' => $cid, 'merchant_id' => $m->id])->first();
            if (! $rel || $rel->status !== 'approved') {
                throw DomainError::forbidden('no_relation', 'Aucune relation commerciale approuvée avec ce commerçant.');
            }
            $terms = MerchantTerms::where(['relation_id' => $rel->id, 'version' => $rel->current_terms_version])->first();
            $rows = CodCollection::where(['company_id' => $cid, 'merchant_id' => $m->id])->whereIn('public_id', $codPublicIds)->lockForUpdate()->get();
            if ($rows->isEmpty() || $rows->count() !== count(array_unique($codPublicIds))) {
                throw DomainError::rule('invalid_selection', 'Sélection invalide.');
            }
            foreach ($rows as $r) {
                if ($r->status !== 'reconciled' || $r->payout_id) {
                    throw DomainError::conflict('not_reconciled', 'Fonds non rapprochés ou déjà inclus dans un lot.');
                }
            }
            $acc = self::activeAccount('merchant', $m->id);
            if (! $acc || ! $acc->verified_at) {
                throw DomainError::rule('account_missing', 'Compte de versement du commerçant non vérifié.');
            }
            $gross = (int) $rows->sum('remitted_xof');
            $available = -1 * Ledger::balance(self::codAvailable($cid, $m->id));
            if ($gross <= 0 || $gross > $available) {
                throw DomainError::rule('insufficient_funds', 'Fonds disponibles insuffisants.');
            }
            $fees = $terms ? intdiv($gross * (int) $terms->cod_fee_bps, 10000) : 0;
            $p = TenantPayout::create(['reference' => Platform::reference('RVC', 'tenant_payouts'), 'company_id' => $cid, 'kind' => 'merchant', 'gross_xof' => $gross, 'fees_xof' => $fees, 'net_xof' => $gross - $fees, 'status' => 'prepared', 'prepared_by' => $by->id]);
            TenantPayoutLine::create(['payout_id' => $p->id, 'beneficiary_type' => 'merchant', 'beneficiary_id' => $m->id, 'payout_account_id' => $acc->id, 'beneficiary_masked' => $acc->masked, 'gross_xof' => $gross, 'fees_xof' => $fees, 'net_xof' => $gross - $fees, 'items' => $rows->count()]);
            CodCollection::whereIn('id', $rows->pluck('id'))->update(['payout_id' => $p->id]);
            Ledger::post('payout_reserve', $p->reference, 'payout_reserve:'.$p->id, [[self::codAvailable($cid, $m->id), $gross], [self::codReserved($cid, $m->id), -$gross]], $cid, $by, 'Réservation lot '.$p->reference);

            return $p;
        });
    }

    public static function approve(TenantPayout $p, User $by): TenantPayout
    {
        return DB::transaction(function () use ($p, $by) {
            $p = TenantPayout::whereKey($p->id)->lockForUpdate()->first();
            if ($p->status !== 'prepared') {
                throw DomainError::conflict('payout_state', 'Lot déjà traité.');
            }
            if ($p->prepared_by === $by->id) {
                throw DomainError::forbidden('same_person', 'L\'approbateur doit être distinct du préparateur.');
            }
            $p->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now()]);

            return $p;
        });
    }

    public static function reject(TenantPayout $p, User $by, string $reason): TenantPayout
    {
        return DB::transaction(function () use ($p, $by, $reason) {
            $p = TenantPayout::whereKey($p->id)->lockForUpdate()->first();
            if (! in_array($p->status, ['prepared', 'approved'], true)) {
                throw DomainError::conflict('payout_state', 'Lot déjà traité.');
            }
            foreach (LedgerEntry::where('type', 'payout_reserve')->where('reference', $p->reference)->get() as $e) {
                Ledger::reverse($e, $by, 'Lot refusé : '.$reason);
            }
            CodCollection::where('payout_id', $p->id)->update(['payout_id' => null]);
            $p->update(['status' => 'rejected', 'reject_reason' => $reason]);
            if ($p->kind === 'merchant') {
                foreach (TenantPayoutLine::where('payout_id', $p->id)->get() as $ml) {
                    Merchant::notify((int) $ml->beneficiary_id, 'payouts.read', 'cod', 'Reversement '.$p->reference.' refusé : fonds de nouveau disponibles', '/reversements', 'payout-rej:'.$p->id);
                }
            }

            return $p;
        });
    }

    public static function confirm(TenantPayout $p, User $by, string $reference, UploadedFile $proof): TenantPayout
    {
        return DB::transaction(function () use ($p, $by, $reference, $proof) {
            $p = TenantPayout::whereKey($p->id)->lockForUpdate()->first();
            if ($p->status !== 'approved') {
                throw DomainError::conflict('payout_state', 'Seul un lot approuvé peut être confirmé.');
            }
            if ($p->prepared_by === $by->id) {
                throw DomainError::forbidden('same_person', 'La confirmation doit être faite par une personne distincte du préparateur.');
            }
            if (TenantPayout::where('proof_reference', $reference)->exists() || Refund::where('provider_reference', $reference)->exists()) {
                throw DomainError::conflict('duplicate_reference', 'Référence de paiement déjà utilisée.');
            }
            $path = $proof->store('payout-proofs/'.$p->company_id, 'local');
            $cid = $p->company_id;
            foreach (TenantPayoutLine::where('payout_id', $p->id)->get() as $l) {
                if ($p->kind === 'courier') {
                    $postings = [[self::courierReserved($l->beneficiary_id), (int) $l->gross_xof], [self::cash($cid), -(int) $l->net_xof]];
                } else {
                    $postings = [[self::codReserved($cid, $l->beneficiary_id), (int) $l->gross_xof], [self::codCash($cid), -(int) $l->net_xof]];
                    if ($l->fees_xof > 0) {
                        $postings[] = [Ledger::account("company:$cid:cod_fee_revenue", 'revenue', 'company', $cid), -(int) $l->fees_xof];
                    }
                }
                Ledger::post('payout_paid', $p->reference, 'payout_paid:'.$p->id.':'.$l->id, $postings, $cid, $by, 'Versement réf. '.$reference);
            }
            if ($p->kind === 'merchant') {
                $ships = CodCollection::where('payout_id', $p->id)->pluck('shipment_id');
                CodCollection::where('payout_id', $p->id)->update(['status' => 'settled']);
                Shipment::whereIn('id', $ships)->update(['cod_status' => 'settled']);
                Platform::emit('cod.settled', 'payout', $p->public_id, $cid);
                foreach (TenantPayoutLine::where('payout_id', $p->id)->get() as $ml) {
                    Merchant::notify((int) $ml->beneficiary_id, 'payouts.read', 'cod', 'Reversement '.$p->reference.' effectué : '.$ml->net_xof.' F CFA', '/reversements', 'payout-paid:'.$p->id);
                }
            }
            $p->update(['status' => 'paid', 'confirmed_by' => $by->id, 'proof_reference' => $reference, 'proof_path' => $path, 'paid_at' => now()]);

            return $p;
        });
    }

    // ---------- Remboursements (D16/D17) ----------
    public static function refundable(Shipment $s): int
    {
        $already = (int) Refund::where('shipment_id', $s->id)->whereIn('status', ['requested', 'approved', 'paid'])->sum('amount_xof');

        return max(0, (int) $s->paid_xof - $already);
    }

    public static function requestRefund(Shipment $s, User $by, array $d): Refund
    {
        return DB::transaction(function () use ($s, $by, $d) {
            $s = Shipment::whereKey($s->id)->lockForUpdate()->first();
            $cap = self::refundable($s);
            if ($d['amount_xof'] > $cap) {
                throw DomainError::rule('over_refund', 'Montant supérieur au remboursable ('.$cap.' F CFA : payé moins remboursements antérieurs).');
            }

            return Refund::create([
                'reference' => Platform::reference('RMB', 'refunds'), 'company_id' => $s->company_id, 'shipment_id' => $s->id, 'claim_id' => $d['claim_id'] ?? null,
                'amount_xof' => $d['amount_xof'], 'reason' => $d['reason'], 'note' => $d['note'] ?? null, 'method' => $d['method'], 'status' => 'requested', 'prepared_by' => $by->id,
            ]);
        });
    }

    public static function decideRefund(Refund $f, User $by, bool $approve, ?string $reason): Refund
    {
        return DB::transaction(function () use ($f, $by, $approve, $reason) {
            $f = Refund::whereKey($f->id)->lockForUpdate()->first();
            if ($f->status !== 'requested') {
                throw DomainError::conflict('refund_state', 'Demande déjà traitée.');
            }
            if ($f->prepared_by === $by->id) {
                throw DomainError::forbidden('same_person', 'La validation doit être faite par une personne distincte du demandeur.');
            }
            $f->update($approve ? ['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now()] : ['status' => 'rejected', 'approved_by' => $by->id, 'reject_reason' => $reason]);

            return $f;
        });
    }

    public static function confirmRefund(Refund $f, User $by, string $reference, UploadedFile $proof): Refund
    {
        return DB::transaction(function () use ($f, $by, $reference, $proof) {
            $f = Refund::whereKey($f->id)->lockForUpdate()->first();
            if ($f->status !== 'approved') {
                throw DomainError::conflict('refund_state', 'Seul un remboursement approuvé peut être marqué traité.');
            }
            if (Refund::where('provider_reference', $reference)->exists() || TenantPayout::where('proof_reference', $reference)->exists()) {
                throw DomainError::conflict('duplicate_reference', 'Référence déjà utilisée.');
            }
            $path = $proof->store('refund-proofs/'.$f->company_id, 'local');
            $cid = $f->company_id;
            Ledger::post('refund_paid', $f->reference, 'refund_paid:'.$f->id, [
                [Ledger::account("company:$cid:refunds", 'expense', 'company', $cid), (int) $f->amount_xof],
                [self::cash($cid), -(int) $f->amount_xof],
            ], $cid, $by, 'Remboursement réf. '.$reference);
            $f->update(['status' => 'paid', 'processed_by' => $by->id, 'provider_reference' => $reference, 'proof_path' => $path, 'paid_at' => now()]);
            $s = Shipment::find($f->shipment_id);
            $s->update(['payment_status' => self::refundable($s) === 0 && $s->paid_xof > 0 && (int) Refund::where('shipment_id', $s->id)->where('status', 'paid')->sum('amount_xof') >= $s->paid_xof ? 'refunded' : 'partial_refund']);
            Platform::emit('refund.paid', 'refund', $f->public_id, $cid);

            return $f;
        });
    }
}
