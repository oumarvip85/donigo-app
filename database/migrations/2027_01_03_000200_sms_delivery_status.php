<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ajout seul (non destructif) : accusé de réception Orange (DR) par SMS. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->string('delivery_status', 30)->nullable()->after('provider_id');
            $t->timestamp('delivery_at')->nullable()->after('delivery_status');
            $t->index('provider_id');
        });
    }

    public function down(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->dropIndex(['provider_id']);
            $t->dropColumn(['delivery_status', 'delivery_at']);
        });
    }
};
