<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Additif : type de véhicule demandé (la recherche ne sollicite que ce véhicule) ; nom du destinataire facultatif.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_requests', function (Blueprint $t) {
            $t->string('vehicle_type', 20)->nullable()->after('parcel_size');
            $t->string('recipient_name', 120)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('delivery_requests', function (Blueprint $t) {
            $t->dropColumn('vehicle_type');
        });
    }
};
