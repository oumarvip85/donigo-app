<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase C (expéditeur particulier) : carnet d'adresses, destinataires, messagerie expéditeur ↔ livreur, contenu et code de remise. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_requests', function (Blueprint $t) {
            $t->string('content_category', 30)->nullable()->after('parcel_description');
            $t->unsignedBigInteger('declared_value_xof')->nullable()->after('content_category');
            $t->text('delivery_code')->nullable()->after('declared_value_xof'); // chiffré, visible de l'expéditeur seul
        });
        Schema::create('sender_addresses', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('owner_type', 20);
            $t->unsignedBigInteger('owner_id');
            $t->string('label', 60);
            $t->string('commune', 80);
            $t->string('address', 255);
            $t->string('landmark', 255)->nullable();
            $t->string('contact_name', 120)->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('notes', 500)->nullable();
            $t->decimal('lat', 9, 6)->nullable();
            $t->decimal('lng', 9, 6)->nullable();
            $t->boolean('is_default')->default(false);
            $t->timestamps();
            $t->index(['owner_type', 'owner_id']);
        });
        Schema::create('sender_recipients', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('owner_type', 20);
            $t->unsignedBigInteger('owner_id');
            $t->string('first_name', 80);
            $t->string('last_name', 80)->nullable();
            $t->string('phone', 20);
            $t->string('commune', 80)->nullable();
            $t->string('address', 255)->nullable();
            $t->string('landmark', 255)->nullable();
            $t->string('notes', 500)->nullable();
            $t->timestamps();
            $t->index(['owner_type', 'owner_id']);
        });
        Schema::create('shipment_messages', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('shipment_id')->constrained()->restrictOnDelete();
            $t->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('author_side', 10); // sender, courier
            $t->text('body')->nullable();
            $t->string('attachment_path')->nullable();
            $t->string('attachment_mime', 80)->nullable();
            $t->timestamp('read_at')->nullable();
            $t->string('idempotency_key', 80)->nullable()->unique();
            $t->timestamps();
            $t->index(['shipment_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_messages');
        Schema::dropIfExists('sender_recipients');
        Schema::dropIfExists('sender_addresses');
        Schema::table('delivery_requests', fn (Blueprint $t) => $t->dropColumn(['content_category', 'declared_value_xof', 'delivery_code']));
    }
};
