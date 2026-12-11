<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Additive : paramètres non secrets, mode test/production, traçabilité de la dernière configuration. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integration_configs', function (Blueprint $t) {
            $t->string('mode', 10)->nullable()->after('provider');
            $t->json('public_config')->nullable()->after('secret');
            $t->foreignId('configured_by')->nullable()->after('last_test_result')->constrained('users')->nullOnDelete();
            $t->timestamp('configured_at')->nullable()->after('configured_by');
        });
    }

    public function down(): void
    {
        Schema::table('integration_configs', function (Blueprint $t) {
            $t->dropConstrainedForeignId('configured_by');
            $t->dropColumn(['mode', 'public_config', 'configured_at']);
        });
    }
};
