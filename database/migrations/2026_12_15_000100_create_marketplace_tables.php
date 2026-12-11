<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Place de marché (D25–D30) : demandes ouvertes, offres par vagues et contre-offres.
 * Additive uniquement : nouvelles tables et colonnes facultatives.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('first_name', 80)->nullable()->after('name');
            $t->string('last_name', 80)->nullable()->after('first_name');
        });

        Schema::table('courier_profiles', function (Blueprint $t) {
            $t->boolean('independent')->default(false)->after('company_id');
            $t->boolean('marketplace')->default(false)->after('independent'); // reçoit les demandes ouvertes
            $t->foreignId('marketplace_by')->nullable()->after('marketplace')->constrained('users')->nullOnDelete();
            $t->timestamp('marketplace_at')->nullable()->after('marketplace_by');
            $t->boolean('accepts_bookings')->default(true)->after('marketplace_at');
        });

        Schema::create('delivery_requests', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('reference', 20)->unique();
            $t->foreignId('sender_user_id')->constrained('users')->restrictOnDelete();
            $t->string('owner_type', 20); // customer, merchant
            $t->unsignedBigInteger('owner_id');
            $t->string('status', 20)->index(); // searching, matched, cancelled, expired
            $t->string('mode', 20)->default('now'); // now, scheduled
            $t->timestamp('scheduled_at')->nullable();
            $t->string('pickup_label');
            $t->string('pickup_commune', 80);
            $t->decimal('pickup_lat', 9, 6)->nullable();
            $t->decimal('pickup_lng', 9, 6)->nullable();
            $t->string('pickup_contact', 120);
            $t->string('pickup_phone', 20);
            $t->string('pickup_notes', 500)->nullable();
            $t->string('dropoff_label');
            $t->string('dropoff_commune', 80);
            $t->decimal('dropoff_lat', 9, 6)->nullable();
            $t->decimal('dropoff_lng', 9, 6)->nullable();
            $t->string('recipient_name', 120);
            $t->string('recipient_phone', 20);
            $t->string('dropoff_notes', 500)->nullable();
            $t->string('parcel_size', 20); // small, medium, large
            $t->string('parcel_description', 200);
            $t->unsignedInteger('weight_g')->nullable();
            $t->boolean('fragile')->default(false);
            $t->unsignedBigInteger('proposed_price_xof');
            $t->unsignedBigInteger('agreed_price_xof')->nullable();
            $t->string('payment_mode', 20); // cash_pickup, cash_delivery, prepaid
            $t->unsignedSmallInteger('wave')->default(0);
            $t->timestamp('next_wave_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->foreignId('shipment_id')->nullable()->constrained('shipments')->nullOnDelete();
            $t->unsignedBigInteger('matched_courier_id')->nullable();
            $t->text('cancel_reason')->nullable();
            $t->json('reminders_sent')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['owner_type', 'owner_id', 'created_at']);
            $t->index(['status', 'next_wave_at']);
        });

        Schema::create('request_offers', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('request_id')->constrained('delivery_requests')->restrictOnDelete();
            $t->foreignId('courier_id')->constrained('courier_profiles')->restrictOnDelete();
            $t->unsignedSmallInteger('wave');
            $t->unsignedInteger('distance_m')->nullable();
            $t->string('status', 20)->index(); // sent, countered, accepted, declined, expired, withdrawn
            $t->unsignedBigInteger('counter_price_xof')->nullable();
            $t->timestamp('expires_at');
            $t->timestamp('responded_at')->nullable();
            $t->timestamps();
            $t->unique(['request_id', 'courier_id']);
            $t->index(['courier_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_offers');
        Schema::dropIfExists('delivery_requests');
        Schema::table('courier_profiles', function (Blueprint $t) {
            $t->dropConstrainedForeignId('marketplace_by');
            $t->dropColumn(['independent', 'marketplace', 'marketplace_at', 'accepts_bookings']);
        });
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['first_name', 'last_name']);
        });
    }
};
