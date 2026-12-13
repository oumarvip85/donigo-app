<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Demande du propriétaire : 2 minutes pour accepter une demande (au lieu de 60 s). Modifie uniquement la clé
 * marketplace.offer_ttl_seconds si elle est inférieure à 120 ; les autres réglages restent tels quels. Réversible.
 * La valeur reste modifiable ensuite dans /admin (Place de marché).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->set(fn (int $v) => $v < 120 ? 120 : $v);
    }

    public function down(): void
    {
        $this->set(fn (int $v) => $v === 120 ? 60 : $v);
    }

    private function set(callable $f): void
    {
        $row = DB::table('platform_settings')->where('section', 'marketplace')->first();
        if (! $row) {
            return; // valeur par défaut du code (120 s)
        }
        $value = json_decode($row->value, true) ?: [];
        if (! array_key_exists('offer_ttl_seconds', $value)) {
            return;
        }
        $new = $f((int) $value['offer_ttl_seconds']);
        if ($new === (int) $value['offer_ttl_seconds']) {
            return;
        }
        $value['offer_ttl_seconds'] = $new;
        DB::table('platform_settings')->where('id', $row->id)->update(['value' => json_encode($value), 'version' => $row->version + 1, 'updated_at' => now()]);
    }
};
