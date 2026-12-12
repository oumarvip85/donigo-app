<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sessions mobiles : les jetons sans échéance (D47 v2) reçoivent la fenêtre d'inactivité glissante
 * (90 j par défaut), renouvelée à chaque usage. Mise à jour de données uniquement, aucune suppression.
 */
return new class extends Migration
{
    private function mobile()
    {
        return DB::table('personal_access_tokens')
            ->where(fn ($q) => $q->where('name', 'like', 'b:%')->orWhere('name', 'like', 'l:%')->orWhere('name', 'like', 'd:%'))
            ->whereNotIn('name', ['b:web', 'l:web', 'd:web']);
    }

    public function up(): void
    {
        $this->mobile()->whereNull('expires_at')->update(['expires_at' => now()->addDays(max(7, (int) config('donigo.mobile_session_idle_days', 90)))]);
    }

    public function down(): void
    {
        // retour à l'état précédent (sans échéance) pour les jetons mobiles encore valides
        $this->mobile()->where('expires_at', '>', now()->addMinutes(15))->update(['expires_at' => null]);
    }
};
