<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ajout seul (non destructif) : numéro de plaque d'immatriculation du véhicule motorisé du livreur. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courier_profiles', function (Blueprint $t) {
            $t->string('plate_number', 20)->nullable()->after('zone');
        });
    }

    public function down(): void
    {
        Schema::table('courier_profiles', function (Blueprint $t) {
            $t->dropColumn('plate_number');
        });
    }
};
