<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ajout seul (non destructif) : envoi en gare routière (compagnie, ville de destination, frais de car fixés par l'expéditeur). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_requests', function (Blueprint $t) {
            $t->json('station')->nullable()->after('dropoff_notes');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_requests', function (Blueprint $t) {
            $t->dropColumn('station');
        });
    }
};
