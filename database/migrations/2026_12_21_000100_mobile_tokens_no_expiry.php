<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sessions mobiles permanentes (D47) : les jetons des applications (Expéditeur b:, Livreur l:, Entreprise d:)
 * encore valides perdent leur échéance. Mise à jour de données uniquement, aucune suppression ;
 * les jetons « web » ne sont pas touchés. Retour arrière : redonner une échéance de 72 h.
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
        $this->mobile()->whereNotNull('expires_at')->where('expires_at', '>', now()->addMinutes(15))->update(['expires_at' => null]);
    }

    public function down(): void
    {
        $this->mobile()->whereNull('expires_at')->update(['expires_at' => now()->addHours(72)]);
    }
};
