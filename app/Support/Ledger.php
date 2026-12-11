<?php

namespace App\Support;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Ledger en partie double. Montants en entiers XOF. Débit > 0, crédit < 0.
 * Une écriture est équilibrée (somme nulle), immuable et idempotente (clé unique).
 * Une correction se fait par contre-écriture (reverse()).
 */
class Ledger
{
    public static function account(string $code, string $kind, ?string $ownerType = null, ?int $ownerId = null): LedgerAccount
    {
        return LedgerAccount::firstOrCreate(['code' => $code], ['kind' => $kind, 'owner_type' => $ownerType, 'owner_id' => $ownerId]);
    }

    /** Comptes conventionnels. */
    public static function companyPayable(int $companyId): LedgerAccount
    {
        return self::account("company:$companyId:payable", 'payable', 'company', $companyId);
    }

    public static function companyReserved(int $companyId): LedgerAccount
    {
        return self::account("company:$companyId:reserved", 'payable', 'company', $companyId);
    }

    public static function platformCommission(): LedgerAccount
    {
        return self::account('platform:commission', 'revenue');
    }

    public static function platformClearing(): LedgerAccount
    {
        return self::account('platform:clearing', 'clearing');
    }

    public static function platformCash(): LedgerAccount
    {
        return self::account('platform:cash', 'cash');
    }

    /**
     * @param  array<int, array{0: LedgerAccount, 1: int}>  $postings
     */
    public static function post(string $type, string $reference, string $idempotencyKey, array $postings, ?int $companyId = null, ?User $by = null, ?string $memo = null, ?int $reverses = null): LedgerEntry
    {
        if (count($postings) < 2) {
            throw new InvalidArgumentException('Une écriture exige au moins deux lignes.');
        }
        $sum = 0;
        foreach ($postings as [$acc, $amount]) {
            if (! is_int($amount) || $amount === 0) {
                throw new InvalidArgumentException('Montant entier non nul requis.');
            }
            $sum += $amount;
        }
        if ($sum !== 0) {
            throw new InvalidArgumentException('Écriture déséquilibrée.');
        }

        return DB::transaction(function () use ($type, $reference, $idempotencyKey, $postings, $companyId, $by, $memo, $reverses) {
            $existing = LedgerEntry::where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }
            $entry = LedgerEntry::create([
                'public_id' => (string) Str::uuid(),
                'type' => $type,
                'reference' => $reference,
                'idempotency_key' => $idempotencyKey,
                'memo' => $memo,
                'company_id' => $companyId,
                'reverses_entry_id' => $reverses,
                'created_by' => $by?->id,
                'occurred_at' => now(),
            ]);
            foreach ($postings as [$acc, $amount]) {
                $entry->postings()->create(['account_id' => $acc->id, 'amount' => $amount]);
            }

            return $entry;
        });
    }

    public static function reverse(LedgerEntry $entry, User $by, string $reason): LedgerEntry
    {
        $postings = $entry->postings()->with('account')->get()->map(fn ($p) => [$p->account, -1 * (int) $p->amount])->all();

        return self::post('reversal', $entry->reference, 'reversal:'.$entry->id, $postings, $entry->company_id, $by, $reason, $entry->id);
    }

    /** Solde d'un compte (débits - crédits). Pour un compte de passif, solde négatif = dû au titulaire. */
    public static function balance(LedgerAccount|string $account): int
    {
        $id = $account instanceof LedgerAccount ? $account->id : LedgerAccount::where('code', $account)->value('id');

        return $id ? (int) DB::table('ledger_postings')->where('account_id', $id)->sum('amount') : 0;
    }

    /** Montant disponible dû à un partenaire (positif). */
    public static function companyAvailable(int $companyId): int
    {
        return -1 * self::balance("company:$companyId:payable");
    }

    public static function companyReservedAmount(int $companyId): int
    {
        return -1 * self::balance("company:$companyId:reserved");
    }
}
