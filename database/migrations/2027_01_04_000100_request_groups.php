<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ajout seul (non destructif) : envoi groupé (plusieurs colis, une collecte, un seul livreur). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_groups', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('reference', 30)->unique();
            $t->unsignedBigInteger('sender_user_id');
            $t->string('owner_type', 20);
            $t->unsignedBigInteger('owner_id');
            $t->string('status', 20)->default('searching');
            $t->unsignedBigInteger('matched_courier_id')->nullable();
            $t->json('stop_order')->nullable();
            $t->unsignedInteger('version')->default(0);
            $t->timestamps();
            $t->index(['owner_type', 'owner_id']);
        });
        Schema::table('delivery_requests', function (Blueprint $t) {
            $t->unsignedBigInteger('group_id')->nullable()->after('station');
            $t->unsignedSmallInteger('group_position')->nullable()->after('group_id');
            $t->index('group_id');
        });
        Schema::table('shipments', function (Blueprint $t) {
            $t->unsignedBigInteger('request_group_id')->nullable();
            $t->index('request_group_id');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $t) {
            $t->dropIndex(['request_group_id']);
            $t->dropColumn('request_group_id');
        });
        Schema::table('delivery_requests', function (Blueprint $t) {
            $t->dropIndex(['group_id']);
            $t->dropColumn(['group_id', 'group_position']);
        });
        Schema::dropIfExists('request_groups');
    }
};
