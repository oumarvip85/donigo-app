<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Envoi groupé : contre-offre du livreur colis par colis (ajout de colonne seulement). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('request_offers', function (Blueprint $t) {
            $t->json('counter_prices')->nullable()->after('counter_price_xof');
        });
    }

    public function down(): void
    {
        Schema::table('request_offers', function (Blueprint $t) {
            $t->dropColumn('counter_prices');
        });
    }
};
