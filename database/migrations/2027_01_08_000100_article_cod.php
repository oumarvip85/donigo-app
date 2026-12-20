<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ajout seul : prix de l'article encaissé à la livraison par le livreur pour le vendeur (place de marché). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_requests', function (Blueprint $t) {
            $t->unsignedInteger('article_xof')->nullable()->after('payment_mode');
        });
        Schema::table('shipments', function (Blueprint $t) {
            $t->index(['courier_id', 'cod_status']);
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $t) {
            $t->dropIndex(['courier_id', 'cod_status']);
        });
        Schema::table('delivery_requests', function (Blueprint $t) {
            $t->dropColumn('article_xof');
        });
    }
};
