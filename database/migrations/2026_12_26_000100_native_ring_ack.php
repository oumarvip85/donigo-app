<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sonnerie native du livreur (ajout de colonnes uniquement, aucune donnée modifiée) :
 * - device_tokens.ring : capacité de l'installation (« native » = sonnerie jouée par l'application, push données) ;
 * - device_tokens.channel_state : dernier état connu du téléphone (mode sonnerie, volume, canal, autorisation) ;
 * - push_attempts.received_at / rang_at / ring_state : accusé envoyé par le téléphone à la réception (preuve de sonnerie).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_tokens', function (Blueprint $t) {
            $t->string('ring', 20)->nullable()->after('notifications_allowed');
            $t->string('channel_state', 160)->nullable()->after('ring');
        });
        Schema::table('push_attempts', function (Blueprint $t) {
            $t->timestamp('received_at')->nullable()->after('opened_at');
            $t->timestamp('rang_at')->nullable()->after('received_at');
            $t->string('ring_state', 160)->nullable()->after('rang_at');
        });
    }

    public function down(): void
    {
        Schema::table('push_attempts', fn (Blueprint $t) => $t->dropColumn(['received_at', 'rang_at', 'ring_state']));
        Schema::table('device_tokens', fn (Blueprint $t) => $t->dropColumn(['ring', 'channel_state']));
    }
};
