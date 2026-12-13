<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// D50 : distance du trajet et prix minimum par palier enregistrés à la création (ajout de colonnes facultatives, sans perte).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_requests', function (Blueprint $t) {
            $t->unsignedInteger('trip_distance_m')->nullable()->after('dropoff_lng');
            $t->string('trip_distance_source', 10)->nullable()->after('trip_distance_m');
            $t->unsignedInteger('min_price_xof')->nullable()->after('trip_distance_source');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_requests', fn (Blueprint $t) => $t->dropColumn(['trip_distance_m', 'trip_distance_source', 'min_price_xof']));
    }
};
