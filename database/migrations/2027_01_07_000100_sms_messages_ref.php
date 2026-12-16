<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ajout seul : référence métier d'un SMS automatique (anti-doublon par événement). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->string('ref', 60)->nullable()->after('purpose');
            $t->index(['purpose', 'ref']);
        });
    }

    public function down(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->dropIndex(['purpose', 'ref']);
            $t->dropColumn('ref');
        });
    }
};
