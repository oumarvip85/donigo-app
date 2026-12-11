<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Additive : code de collecte à 6 chiffres, connu de l'expéditeur seul (jamais montré au livreur).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $t) {
            $t->string('pickup_code', 12)->nullable()->after('reference');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', fn (Blueprint $t) => $t->dropColumn('pickup_code'));
    }
};
