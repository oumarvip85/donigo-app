<?php

namespace App\Domain;

use App\Models\BatchLine;
use App\Models\CompanySetting;
use App\Models\DeliveryCompany;
use App\Models\IntegrationConfig;
use App\Models\MerchantInvoice;
use App\Models\MerchantOrganization;
use App\Models\MerchantRelation;
use App\Models\MerchantTerms;
use App\Models\ParcelTemplate;
use App\Models\PickupBooking;
use App\Models\Quote;
use App\Models\ServiceLevel;
use App\Models\Shipment;
use App\Models\ShipmentBatch;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Merchant;
use App\Support\Platform;
use App\Support\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Envois des commerçants (B03–B08, B20, B21) : validation serveur des lignes, devis versionné, créneaux de collecte
 * à capacité, confirmation atomique et idempotente, facturation selon les conditions approuvées (D34).
 */
class MerchantShipping
{
    public const CSV_HEADER = ['reference_commande', 'destinataire', 'telephone', 'adresse', 'commune', 'gabarit', 'poids_g', 'contenu', 'valeur_declaree', 'montant_cod'];

    public const MAX_LINES = 500;

    public static function normalizePhone(?string $p): ?string
    {
        $p = preg_replace('/[\s.\-]/', '', (string) $p);
        if (preg_match('/^0\d{9}$/', $p)) {
            return '+225'.$p;
        }
        if (preg_match('/^225\d{10}$/', $p)) {
            return '+'.$p;
        }

        return $p === '' ? null : $p;
    }

    /** Nettoie une ligne saisie ou importée (types entiers, chaînes bornées). */
    public static function clean(array $in): array
    {
        $s = fn ($k, $n = 255) => ($v = trim((string) ($in[$k] ?? ''))) === '' ? null : mb_substr($v, 0, $n);
        $i = function ($k) use ($in) {
            $v = trim((string) ($in[$k] ?? ''));
            if ($v === '') {
                return null;
            }
            $v = str_replace([' ', "\u{202F}", "\u{00A0}"], '', $v);

            return preg_match('/^\d{1,10}$/', $v) ? (int) $v : $v;
        };

        return ['external_ref' => $s('external_ref', 60), 'recipient_name' => $s('recipient_name', 120), 'recipient_phone' => self::normalizePhone($s('recipient_phone', 30)),
            'destination_label' => $s('destination_label'), 'destination_commune' => $s('destination_commune', 80), 'template' => $s('template', 30), 'weight_g' => $i('weight_g'),
            'content' => $s('content', 160), 'declared_value_xof' => $i('declared_value_xof'), 'cod_amount_xof' => $i('cod_amount_xof')];
    }

    /** @return array{0: array<string,string>, 1: array<string,string>} erreurs bloquantes, avertissements */
    public static function validateLine(array $d, int $companyId, MerchantTerms $terms, array $siblings = []): array
    {
        $e = [];
        $w = [];
        foreach (['recipient_name' => 'Destinataire requis.', 'destination_label' => 'Adresse ou repère requis.', 'destination_commune' => 'Commune requise.'] as $k => $msg) {
            if (empty($d[$k])) {
                $e[$k] = $msg;
            }
        }
        if (empty($d['recipient_phone'])) {
            $e['recipient_phone'] = 'Téléphone requis.';
        } elseif (! preg_match('/^\+225\d{10}$/', $d['recipient_phone'])) {
            $e['recipient_phone'] = 'Format attendu : +225 suivi de 10 chiffres.';
        }
        if (! empty($d['destination_commune']) && ! Pricing::areaFor($companyId, $d['destination_commune'])) {
            $e['destination_commune'] = 'Commune hors couverture du transporteur.';
        }
        if (! is_int($d['weight_g'] ?? null) || $d['weight_g'] < 1 || $d['weight_g'] > 100000) {
            $e['weight_g'] = 'Poids en grammes requis (1 à 100 000).';
        }
        if (! empty($d['template'])) {
            $tpl = ParcelTemplate::where(['code' => $d['template'], 'active' => true])->first();
            if (! $tpl) {
                $e['template'] = 'Gabarit inconnu ou inactif.';
            } elseif (is_int($d['weight_g'] ?? null) && $d['weight_g'] > $tpl->max_weight_g) {
                $e['weight_g'] = 'Poids supérieur au maximum du gabarit ('.$tpl->max_weight_g.' g).';
            }
        }
        if (($d['declared_value_xof'] ?? null) !== null && ! is_int($d['declared_value_xof'])) {
            $e['declared_value_xof'] = 'Valeur en F CFA entiers.';
        }
        $cod = $d['cod_amount_xof'] ?? null;
        if ($cod !== null && $cod !== 0) {
            if (! is_int($cod) || $cod < 0) {
                $e['cod_amount_xof'] = 'Montant COD en F CFA entiers.';
            } elseif (! $terms->cod_enabled) {
                $e['cod_amount_xof'] = 'Encaissement à la livraison non autorisé par vos conditions.';
            } elseif ($terms->cod_limit_xof && $cod > $terms->cod_limit_xof) {
                $e['cod_amount_xof'] = 'Montant supérieur au plafond COD ('.$terms->cod_limit_xof.' F CFA).';
            }
        }
        foreach ($siblings as $o) {
            if (! empty($d['external_ref']) && ($o['external_ref'] ?? null) === $d['external_ref']) {
                $e['external_ref'] = 'Référence de commande en double dans le lot.';
            }
            if (! empty($d['recipient_phone']) && ($o['recipient_phone'] ?? null) === $d['recipient_phone'] && ($o['destination_label'] ?? null) === ($d['destination_label'] ?? null)) {
                $w['recipient_phone'] = 'Même destinataire et adresse qu\'une autre ligne : vérifiez le doublon.';
            }
        }

        return [$e, $w];
    }

    public static function revalidate(ShipmentBatch $b, MerchantTerms $terms): void
    {
        $lines = BatchLine::where('batch_id', $b->id)->orderBy('line_no')->get();
        foreach ($lines as $l) {
            $others = $lines->where('id', '!=', $l->id)->pluck('data')->all();
            [$e, $w] = self::validateLine($l->data, $b->company_id, $terms, $others);
            $l->update(['errors' => ['fields' => (object) $e, 'warnings' => (object) $w], 'status' => $e ? 'invalid' : 'ready', 'price_xof' => null]);
        }
    }

    /** Remet le lot en brouillon (toute modification invalide le devis et libère le créneau). */
    public static function touch(ShipmentBatch $b): void
    {
        if ($b->status === 'confirmed' || $b->status === 'cancelled') {
            throw DomainError::conflict('batch_locked', 'Lot déjà confirmé : modification impossible.');
        }
        if ($b->status === 'quoted') {
            Quote::whereIn('id', collect($b->quote['lines'] ?? [])->pluck('quote_id'))->where('status', 'open')->update(['status' => 'expired']);
        }
        $b->update(['status' => 'draft', 'quote' => null, 'quote_total_xof' => null, 'quote_expires_at' => null, 'version' => $b->version + 1]);
    }

    /** @return array<int, array<string,string>> */
    public static function parseCsv(string $raw): array
    {
        if (strlen($raw) > 1024 * 1024) {
            throw DomainError::rule('file_too_large', 'Fichier trop volumineux (1 Mo max).');
        }
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        if (! mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        $rows = preg_split('/\r\n|\n|\r/', trim($raw));
        $first = $rows[0] ?? '';
        $sep = substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',';
        $head = array_map(fn ($h) => mb_strtolower(trim($h)), str_getcsv($first, $sep, '"', ''));
        if ($head !== self::CSV_HEADER) {
            throw DomainError::rule('csv_header', 'En-tête invalide : utilisez le modèle (colonnes '.implode(', ', self::CSV_HEADER).').');
        }
        $out = [];
        foreach (array_slice($rows, 1) as $n => $row) {
            if (trim($row) === '') {
                continue;
            }
            $cells = str_getcsv($row, $sep, '"', '');
            if (count($cells) !== count(self::CSV_HEADER)) {
                throw DomainError::rule('csv_row', 'Ligne '.($n + 2).' : nombre de colonnes incorrect.');
            }
            $c = array_combine(self::CSV_HEADER, $cells);
            $out[] = ['external_ref' => $c['reference_commande'], 'recipient_name' => $c['destinataire'], 'recipient_phone' => $c['telephone'], 'destination_label' => $c['adresse'],
                'destination_commune' => $c['commune'], 'template' => $c['gabarit'], 'weight_g' => $c['poids_g'], 'content' => $c['contenu'], 'declared_value_xof' => $c['valeur_declaree'], 'cod_amount_xof' => $c['montant_cod']];
            if (count($out) > self::MAX_LINES) {
                throw DomainError::rule('too_many_lines', 'Maximum '.self::MAX_LINES.' lignes par lot.');
            }
        }
        if (! $out) {
            throw DomainError::rule('csv_empty', 'Aucune ligne de colis dans le fichier.');
        }

        return $out;
    }

    public static function service(int $companyId, string $code, MerchantTerms $terms): ServiceLevel
    {
        $level = ServiceLevel::where(['company_id' => $companyId, 'code' => $code, 'active' => true])->first();
        if (! $level) {
            throw DomainError::rule('service_unavailable', 'Service indisponible.');
        }
        if ($terms->services && ! in_array($code, $terms->services, true)) {
            throw DomainError::rule('service_not_allowed', 'Service non autorisé par vos conditions.');
        }

        return $level;
    }

    public static function onlinePaymentAvailable(): bool
    {
        return IntegrationConfig::where('key', 'like', 'payments.%')->where('status', 'active')->exists();
    }

    /** Encours facturable : envois sur facture non facturés + factures émises impayées. */
    public static function outstanding(int $companyId, int $merchantId): int
    {
        $unbilled = (int) Shipment::where(['company_id' => $companyId, 'owner_type' => 'merchant', 'owner_id' => $merchantId, 'billing_mode' => 'invoice'])->whereNull('invoice_id')->where('status', '!=', 'CANCELLED')->sum('price_xof');

        return $unbilled + (int) MerchantInvoice::where(['company_id' => $companyId, 'merchant_id' => $merchantId, 'status' => 'issued'])->sum('amount_xof');
    }

    public static function assertBilling(MerchantTerms $terms, int $companyId, int $merchantId, int $amount): string
    {
        if ($terms->billing_mode === 'invoice') {
            if ((int) $terms->credit_limit_xof <= 0) {
                throw DomainError::rule('credit_unavailable', 'Facturation sur compte non activée par vos conditions.');
            }
            if (self::outstanding($companyId, $merchantId) + $amount > (int) $terms->credit_limit_xof) {
                throw DomainError::rule('credit_limit', 'Plafond de crédit atteint : réglez vos factures ou contactez le transporteur.');
            }

            return 'invoice';
        }
        if (! self::onlinePaymentAvailable()) {
            throw DomainError::rule('payment_unavailable', 'Paiement en ligne indisponible : aucun moyen de paiement configuré. Contactez le transporteur pour une facturation sur compte.');
        }

        return 'prepaid';
    }

    public static function quoteBatch(ShipmentBatch $b, MerchantTerms $terms, string $serviceCode): ShipmentBatch
    {
        return DB::transaction(function () use ($b, $terms, $serviceCode) {
            $b = ShipmentBatch::whereKey($b->id)->lockForUpdate()->first();
            if ($b->status === 'confirmed') {
                throw DomainError::conflict('batch_locked', 'Lot déjà confirmé.');
            }
            self::revalidate($b, $terms);
            $lines = BatchLine::where('batch_id', $b->id)->orderBy('line_no')->get();
            if ($lines->isEmpty()) {
                throw DomainError::rule('batch_empty', 'Le lot ne contient aucun colis.');
            }
            if ($lines->contains('status', 'invalid')) {
                throw DomainError::rule('batch_invalid', $lines->where('status', 'invalid')->count().' ligne(s) à corriger avant le devis.');
            }
            if ($b->status === 'quoted') {
                Quote::whereIn('id', collect($b->quote['lines'] ?? [])->pluck('quote_id'))->where('status', 'open')->update(['status' => 'expired']);
            }
            $level = self::service($b->company_id, $serviceCode, $terms);
            $q = [];
            foreach ($lines as $l) {
                $quote = Pricing::quote($b->company_id, $level, ['origin_commune' => $b->pickup_commune, 'destination_commune' => $l->data['destination_commune'], 'weight_g' => $l->data['weight_g'],
                    'template_code' => $l->data['template'] ?? null, 'owner' => 'merchant:'.$b->merchant_id]);
                $l->update(['price_xof' => $quote->total_xof]);
                $q[] = ['line_no' => $l->line_no, 'quote_id' => $quote->id, 'total_xof' => $quote->total_xof, 'lines' => $quote->breakdown['lines']];
            }
            $total = array_sum(array_column($q, 'total_xof'));
            $fees = [];
            foreach ($q as $x) {
                foreach ($x['lines'] as $fl) {
                    $fees[$fl['code']] ??= ['code' => $fl['code'], 'label' => preg_replace('/ \d.*$/', '', $fl['label']), 'amount' => 0, 'count' => 0];
                    $fees[$fl['code']]['amount'] += $fl['amount'];
                    $fees[$fl['code']]['count']++;
                }
            }
            $cod = (int) $lines->sum(fn ($l) => (int) ($l->data['cod_amount_xof'] ?? 0));
            $billing = self::assertBilling($terms, $b->company_id, $b->merchant_id, $total);
            $b->update(['status' => 'quoted', 'service_level_id' => $level->id, 'billing_mode' => $billing, 'quote_total_xof' => $total, 'quote_expires_at' => now()->addMinutes(30),
                'quote_version' => $b->quote_version + 1, 'version' => $b->version + 1,
                'quote' => ['lines' => $q, 'fees' => array_values($fees), 'discounts' => [], 'tax_note' => 'Aucune taxe configurée', 'total_xof' => $total, 'service' => ['code' => $level->code, 'name' => $level->name],
                    'count' => $lines->count(), 'destinations' => $lines->pluck('data.destination_commune')->unique()->count(),
                    'by_template' => $lines->groupBy(fn ($l) => $l->data['template'] ?: 'sans gabarit')->map->count(), 'cod_total_xof' => $cod, 'cod_fee_bps' => (int) $terms->cod_fee_bps, 'terms_version' => $terms->version]]);

            return $b->fresh();
        });
    }

    // ---------- Créneaux de collecte ----------
    public static function slots(int $companyId, Carbon $date): array
    {
        $s = Tenant::settings($companyId);
        $p = $s['pickup'] ?? Tenant::DEFAULTS['pickup'];
        $day = strtolower($date->copy()->locale('en')->isoFormat('ddd'));
        $hours = $s['hours'][$day] ?? ['closed' => true];
        $tz = $s['general']['timezone'] ?? 'Africa/Abidjan';
        $now = now($tz);
        if ($date->lt($now->copy()->startOfDay()) || $date->gt($now->copy()->addDays((int) ($p['days_ahead'] ?? 7))->endOfDay()) || ! empty($hours['closed'])) {
            return [];
        }
        $out = [];
        foreach ($p['windows'] ?? [] as $win) {
            $start = Carbon::parse($date->toDateString().' '.$win['start'], $tz);
            $booked = PickupBooking::where(['company_id' => $companyId, 'slot_start' => $win['start'], 'status' => 'booked'])->whereDate('slot_date', $date->toDateString())->count();
            $out[] = ['start' => $win['start'], 'end' => $win['end'], 'capacity' => (int) $win['capacity'], 'remaining' => max(0, (int) $win['capacity'] - $booked),
                'available' => $booked < (int) $win['capacity'] && $start->gt($now->copy()->addMinutes((int) ($p['lead_minutes'] ?? 60)))];
        }

        return $out;
    }

    /** Réserve un créneau ; le verrou sur la ligne de paramètres sérialise les réservations d'un transporteur. */
    public static function book(int $companyId, string $date, string $start, string $kind, int $ownerId): array
    {
        CompanySetting::where('company_id', $companyId)->lockForUpdate()->first();
        $slot = collect(self::slots($companyId, Carbon::parse($date)))->firstWhere('start', $start);
        if (! $slot) {
            throw DomainError::rule('slot_unknown', 'Créneau inexistant ou hors période de réservation.');
        }
        if (! $slot['available']) {
            throw DomainError::conflict('slot_full', 'Créneau complet ou trop proche : choisissez-en un autre.');
        }
        PickupBooking::create(['company_id' => $companyId, 'slot_date' => $date, 'slot_start' => $start, 'slot_end' => $slot['end'], 'owner_kind' => $kind, 'owner_id' => $ownerId]);

        return $slot;
    }

    public static function labelCode(): string
    {
        do {
            $c = 'DG'.strtoupper(Str::random(10));
            $c = strtr($c, ['O' => 'P', 'I' => 'J', 'L' => 'M']);
        } while (Shipment::where('label_code', $c)->exists());

        return $c;
    }

    private static function finalize(Shipment $s, User $by, string $billing, ?int $batchId, ?string $content): void
    {
        $tpl = Quote::whereKey($s->quote_id)->value('inputs')['template_code'] ?? null;
        Shipment::whereKey($s->id)->update(['batch_id' => $batchId, 'created_by' => $by->id, 'label_code' => self::labelCode(), 'billing_mode' => $billing, 'content_label' => $content,
            'parcel_template_id' => $tpl ? ParcelTemplate::where('code', $tpl)->value('id') : null]);
    }

    public static function confirmBatch(ShipmentBatch $b, User $by, int $quoteVersion, string $date, string $start): ShipmentBatch
    {
        return DB::transaction(function () use ($b, $by, $quoteVersion, $date, $start) {
            $b = ShipmentBatch::whereKey($b->id)->lockForUpdate()->first();
            if ($b->status === 'confirmed') {
                return $b; // nouvelle tentative : même lot, mêmes références
            }
            if ($b->status !== 'quoted' || (int) $b->quote_version !== $quoteVersion) {
                throw DomainError::conflict('quote_changed', 'Le devis a changé : vérifiez le nouveau montant.');
            }
            if ($b->quote_expires_at->isPast()) {
                throw DomainError::conflict('quote_expired', 'Devis expiré : générez un nouveau devis.');
            }
            [$rel, $terms] = Merchant::relation($b->merchant_id, DeliveryCompany::whereKey($b->company_id)->value('public_id'));
            if ((int) $terms->version !== (int) ($b->quote['terms_version'] ?? 0)) {
                throw DomainError::conflict('terms_changed', 'Vos conditions ont changé : générez un nouveau devis.');
            }
            self::assertBilling($terms, $b->company_id, $b->merchant_id, (int) $b->quote_total_xof);
            $slot = self::book($b->company_id, $date, $start, 'batch', $b->id);
            $byLine = collect($b->quote['lines'])->keyBy('line_no');
            foreach (BatchLine::where('batch_id', $b->id)->orderBy('line_no')->get() as $l) {
                $d = $l->data;
                $s = ShipmentFlow::createFromQuote(Quote::findOrFail($byLine[$l->line_no]['quote_id']), 'merchant', $b->merchant_id, [
                    'origin_label' => $b->pickup_label, 'destination_label' => $d['destination_label'], 'recipient_name' => $d['recipient_name'], 'recipient_phone' => $d['recipient_phone'],
                    'sender_name' => MerchantOrganization::whereKey($b->merchant_id)->value('name'), 'declared_value_xof' => $d['declared_value_xof'] ?? null,
                    'cod_amount_xof' => (int) ($d['cod_amount_xof'] ?? 0)], $b->billing_mode === 'invoice' ? 'invoice' : 'awaiting');
                self::finalize($s, $by, $b->billing_mode, $b->id, $d['content'] ?? null);
                $l->update(['shipment_id' => $s->id]);
            }
            $b->update(['status' => 'confirmed', 'confirmed_at' => now(), 'slot_date' => $date, 'slot_start' => $start, 'slot_end' => $slot['end'], 'version' => $b->version + 1]);
            Platform::emit('batch.confirmed', 'batch', $b->public_id, $b->company_id, ['count' => count($byLine)]);
            Tenant::notify($b->company_id, 'missions.assign', 'shipment', 'Lot '.$b->reference.' confirmé ('.count($byLine).' colis), collecte le '.$date.' à '.$start, '/pro/missions?q='.$b->reference, 'batch:'.$b->id);

            return $b->fresh();
        });
    }

    /** Envoi unitaire B20 : le devis doit correspondre aux données confirmées et appartenir au commerçant. */
    public static function confirmSingle(int $merchantId, MerchantRelation $rel, MerchantTerms $terms, Quote $quote, array $d, User $by): Shipment
    {
        return DB::transaction(function () use ($merchantId, $rel, $terms, $quote, $d, $by) {
            $q = Quote::whereKey($quote->id)->lockForUpdate()->first();
            $in = $q->inputs;
            if ($q->company_id !== $rel->company_id || ($in['owner'] ?? null) !== 'merchant:'.$merchantId) {
                throw new DomainError('not_found', 'Ressource introuvable.', 404);
            }
            foreach (['destination_commune', 'weight_g'] as $k) {
                if (($in[$k] ?? null) != ($d[$k] ?? null)) {
                    throw DomainError::conflict('quote_mismatch', 'Les informations ont changé : recalculez le devis.');
                }
            }
            if (($in['origin_commune'] ?? null) !== $d['pickup_commune'] || ($in['template_code'] ?? null) != ($d['template'] ?? null)) {
                throw DomainError::conflict('quote_mismatch', 'Les informations ont changé : recalculez le devis.');
            }
            if ($q->status === 'confirmed') {
                return Shipment::where('quote_id', $q->id)->firstOrFail(); // rejeu : même envoi
            }
            $billing = self::assertBilling($terms, $rel->company_id, $merchantId, (int) $q->total_xof);
            $s = ShipmentFlow::createFromQuote($q, 'merchant', $merchantId, ['origin_label' => $d['pickup_label'], 'destination_label' => $d['destination_label'], 'recipient_name' => $d['recipient_name'],
                'recipient_phone' => $d['recipient_phone'], 'sender_name' => MerchantOrganization::whereKey($merchantId)->value('name'), 'declared_value_xof' => $d['declared_value_xof'] ?? null,
                'cod_amount_xof' => (int) ($d['cod_amount_xof'] ?? 0)], $billing === 'invoice' ? 'invoice' : 'awaiting');
            self::finalize($s, $by, $billing, null, $d['content'] ?? null);
            if (! empty($d['slot_date']) && ! empty($d['slot_start'])) {
                self::book($rel->company_id, $d['slot_date'], $d['slot_start'], 'shipment', $s->id);
            }

            return $s->fresh();
        });
    }
}
