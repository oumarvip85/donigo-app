<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Additif : position facultative du destinataire, choisie sur la carte (livraison préremplie avec ses coordonnées).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sender_recipients', function (Blueprint $t) {
            $t->decimal('lat', 10, 7)->nullable()->after('landmark');
            $t->decimal('lng', 10, 7)->nullable()->after('lat');
        });
    }

    public function down(): void
    {
        Schema::table('sender_recipients', function (Blueprint $t) {
            $t->dropColumn(['lat', 'lng']);
        });
    }
};
