<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ajout seul (non destructif) : temps restant donné par la navigation Google du livreur (même itinéraire que celui qu'il suit). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracking_states', function (Blueprint $t) {
            $t->unsignedInteger('device_eta_s')->nullable()->after('eta_obs_s');
            $t->timestamp('device_eta_at')->nullable()->after('device_eta_s');
        });
    }

    public function down(): void
    {
        Schema::table('tracking_states', function (Blueprint $t) {
            $t->dropColumn(['device_eta_s', 'device_eta_at']);
        });
    }
};
