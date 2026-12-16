<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lien de suivi du destinataire (jeton secret, révocable) et ville des utilisateurs (déploiement progressif par ville). Ajouts seulement. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_requests', fn (Blueprint $t) => $t->string('track_token', 48)->nullable()->unique()->after('delivery_code'));
        Schema::table('users', fn (Blueprint $t) => $t->string('city', 80)->nullable()->after('phone'));
    }

    public function down(): void
    {
        Schema::table('delivery_requests', fn (Blueprint $t) => $t->dropColumn('track_token'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('city'));
    }
};
