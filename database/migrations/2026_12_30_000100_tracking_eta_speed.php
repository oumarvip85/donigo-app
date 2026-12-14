<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ajout seul (non destructif) : vitesse réelle observée le long de l'itinéraire, pour un temps d'arrivée vivant. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracking_states', function (Blueprint $t) {
            $t->float('eta_speed_mps')->nullable()->after('remaining_s');
            $t->unsignedInteger('eta_obs_s')->default(0)->after('eta_speed_mps');
        });
    }

    public function down(): void
    {
        Schema::table('tracking_states', function (Blueprint $t) {
            $t->dropColumn(['eta_speed_mps', 'eta_obs_s']);
        });
    }
};
