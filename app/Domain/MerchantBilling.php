<?php

namespace App\Domain;

use App\Models\DeliveryCompany;
use App\Models\MerchantInvoice;
use App\Models\MerchantOrganization;
use App\Models\MerchantRelation;
use App\Models\Shipment;
use App\Models\ShipmentBatch;
use App\Models\TenantPayout;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Ledger;
use App\Support\Merchant;
use App\Support\Platform;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Factures des commerçants facturés sur compte (B13/B14) : émission mensuelle, coordonnées figées, règlement rapproché. */
class MerchantBilling
{
    public const DUE_DAYS = 15;

    public static function issue(int $companyId, int $merchantId, Carbon $start, Carbon $end): ?MerchantInvoice
    {
        return DB::transaction(function () use ($companyId, $merchantId, $start, $end) {
            if (MerchantInvoice::where(['company_id' => $companyId, 'merchant_id' => $merchantId, 'period_start' => $start->toDateString()])->exists()) {
                return null;
            }
            $ships = Shipment::where(['company_id' => $companyId, 'owner_type' => 'merchant', 'owner_id' => $merchantId, 'billing_mode' => 'invoice'])->whereNull('invoice_id')
                ->where('status', '!=', 'CANCELLED')->whereBetween('created_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])->lockForUpdate()->get();
            if ($ships->isEmpty()) {
                return null;
            }
            $lines = $ships->groupBy(fn ($s) => $s->batch_id ?: 0)->map(function ($g, $bid) {
                $b = $bid ? ShipmentBatch::find($bid) : null;

                return ['label' => $b ? 'Lot '.$b->reference.' — '.$b->name : 'Envois unitaires', 'batch' => $b?->reference, 'count' => $g->count(), 'amount_xof' => (int) $g->sum('price_xof'),
                    'services' => $g->groupBy('service')->map->count()];
            })->values()->all();
            $c = DeliveryCompany::findOrFail($companyId);
            $m = MerchantOrganization::findOrFail($merchantId);
            $inv = MerchantInvoice::create([
                'number' => Platform::reference('FAC', 'merchant_invoices', 'number'), 'company_id' => $companyId, 'merchant_id' => $merchantId,
                'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(), 'lines' => $lines, 'amount_xof' => (int) $ships->sum('price_xof'), 'status' => 'issued',
                'due_on' => $end->copy()->addDays(self::DUE_DAYS)->toDateString(),
                'issuer' => ['name' => $c->legal_name, 'trade_name' => $c->trade_name, 'registration_number' => $c->registration_number, 'tax_id' => $c->tax_id, 'city' => $c->city, 'email' => $c->contact_email, 'phone' => $c->contact_phone],
                'billing' => ['name' => $m->billing_name ?: $m->name, 'address' => $m->billing_address ?: $m->address, 'tax_id' => $m->tax_id, 'email' => $m->billing_email ?: $m->contact_email,
                    'contact' => $m->billing_contact ?: $m->contact_name, 'phone' => $m->billing_phone ?: $m->contact_phone, 'version' => $m->billing_version],
            ]);
            Shipment::whereIn('id', $ships->pluck('id'))->update(['invoice_id' => $inv->id]);
            Ledger::post('invoice_issued', $inv->number, 'invoice_issued:'.$inv->id, [
                [self::receivable($companyId, $merchantId), (int) $inv->amount_xof],
                [Ledger::account('company:'.$companyId.':delivery_revenue', 'revenue', 'company', $companyId), -(int) $inv->amount_xof],
            ], $companyId, null, 'Facture '.$inv->number);
            Platform::emit('invoice.updated', 'merchant_invoice', $inv->public_id, $companyId);
            Merchant::notify($merchantId, 'invoices.read', 'invoice', 'Facture '.$inv->number.' émise : '.$inv->amount_xof.' F CFA', '/factures/'.$inv->public_id, 'inv:'.$inv->id);

            return $inv;
        });
    }

    /** Émission mensuelle (planificateur) pour toutes les relations facturées sur compte. */
    public static function issueMonth(Carbon $month): int
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $n = 0;
        $pairs = Shipment::where(['owner_type' => 'merchant', 'billing_mode' => 'invoice'])->whereNull('invoice_id')->whereBetween('created_at', [$start, $end->copy()->endOfDay()])
            ->select('company_id', 'owner_id')->distinct()->get();
        foreach ($pairs as $p) {
            $n += self::issue((int) $p->company_id, (int) $p->owner_id, $start, $end) ? 1 : 0;
        }

        return $n;
    }

    /** Règlement enregistré par le transporteur (aucun moyen en ligne configuré) : référence unique + preuve. */
    public static function recordPayment(MerchantInvoice $inv, User $by, string $reference, UploadedFile $proof): MerchantInvoice
    {
        return DB::transaction(function () use ($inv, $by, $reference, $proof) {
            $inv = MerchantInvoice::whereKey($inv->id)->lockForUpdate()->first();
            if ($inv->status !== 'issued') {
                throw DomainError::conflict('invoice_state', 'Facture déjà réglée ou annulée.');
            }
            if (MerchantInvoice::where('payment_reference', $reference)->exists() || TenantPayout::where('proof_reference', $reference)->exists()) {
                throw DomainError::conflict('duplicate_reference', 'Référence de paiement déjà utilisée.');
            }
            $inv->update(['status' => 'paid', 'paid_at' => now(), 'payment_reference' => $reference, 'receipt_path' => $proof->store('invoice-payments/'.$inv->company_id, 'local'), 'recorded_by' => $by->id]);
            Ledger::post('invoice_paid', $inv->number, 'invoice_paid:'.$inv->id, [
                [Ledger::account('company:'.$inv->company_id.':cash', 'cash', 'company', $inv->company_id), (int) $inv->amount_xof],
                [self::receivable($inv->company_id, $inv->merchant_id), -(int) $inv->amount_xof],
            ], $inv->company_id, $by, 'Règlement facture '.$inv->number);
            Platform::emit('invoice.updated', 'merchant_invoice', $inv->public_id, $inv->company_id);
            Merchant::notify((int) $inv->merchant_id, 'invoices.read', 'invoice', 'Règlement de la facture '.$inv->number.' enregistré', '/factures/'.$inv->public_id, 'inv-paid:'.$inv->id);

            return $inv;
        });
    }

    public static function receivable(int $companyId, int $merchantId)
    {
        return Ledger::account('company:'.$companyId.':merchant:'.$merchantId.':receivable', 'receivable', 'merchant', $merchantId);
    }

    public static function usableRelation(int $companyId, int $merchantId): bool
    {
        return MerchantRelation::where(['company_id' => $companyId, 'merchant_id' => $merchantId])->exists();
    }
}
