<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Relance de sonnerie pendant l'élargissement du cercle de diffusion : un envoi par offre, par téléphone et par relance.
 * Aucune donnée modifiée : colonne ajoutée (0 pour les envois existants), index unique élargi à la relance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('push_attempts', function (Blueprint $t) {
            $t->unsignedSmallInteger('ring_seq')->default(0)->after('kind');
        });
        Schema::table('push_attempts', function (Blueprint $t) {
            $t->unique(['request_offer_id', 'device_token_id', 'ring_seq'], 'push_attempts_offer_device_seq_unique');
        });
        Schema::table('push_attempts', function (Blueprint $t) {
            $t->dropUnique(['request_offer_id', 'device_token_id']);
        });
    }

    public function down(): void
    {
        Schema::table('push_attempts', function (Blueprint $t) {
            $t->unique(['request_offer_id', 'device_token_id']);
        });
        Schema::table('push_attempts', function (Blueprint $t) {
            $t->dropUnique('push_attempts_offer_device_seq_unique');
            $t->dropColumn('ring_seq');
        });
    }
};
