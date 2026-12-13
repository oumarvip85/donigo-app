<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D52 — réception des demandes application fermée (additive, sans perte) :
 * alertes d'offres séparées de la disponibilité, zones de travail déclarées, base du ciblage de chaque offre,
 * journal des envois push (statut FCM, reprises bornées).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courier_profiles', function (Blueprint $t) {
            $t->boolean('receives_offers')->default(true)->after('available'); // alertes d'opportunités (distinct de « en ligne »)
            $t->json('work_zones')->nullable()->after('zone'); // communes de travail déclarées
        });
        Schema::table('request_offers', function (Blueprint $t) {
            $t->string('match_basis', 10)->nullable()->after('distance_m'); // gps | zone
        });
        Schema::table('device_tokens', function (Blueprint $t) {
            $t->string('app_version', 20)->nullable()->after('platform');
            $t->boolean('notifications_allowed')->nullable()->after('app_version'); // dernier état connu de l'autorisation Android
        });
        Schema::create('push_attempts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('request_offer_id')->nullable()->constrained('request_offers')->cascadeOnDelete();
            $t->foreignId('device_token_id')->nullable()->constrained('device_tokens')->nullOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 20)->default('offer'); // offer | test
            $t->string('status', 20)->default('queued'); // queued, sending, fcm_accepted, retry_wait, failed_permanent, expired
            $t->unsignedTinyInteger('retry_count')->default(0);
            $t->timestamp('next_attempt_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->string('fcm_message_id', 200)->nullable();
            $t->string('error_code', 60)->nullable();
            $t->unsignedSmallInteger('http_status')->nullable();
            $t->timestamp('send_started_at')->nullable();
            $t->timestamp('fcm_accepted_at')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->timestamps();
            $t->unique(['request_offer_id', 'device_token_id']);
            $t->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_attempts');
        Schema::table('device_tokens', fn (Blueprint $t) => $t->dropColumn(['app_version', 'notifications_allowed']));
        Schema::table('request_offers', fn (Blueprint $t) => $t->dropColumn('match_basis'));
        Schema::table('courier_profiles', fn (Blueprint $t) => $t->dropColumn(['receives_offers', 'work_zones']));
    }
};
