<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rapports d'erreur des applications mobiles (piles d'appels techniques, sans position ni donnée personnelle). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_diagnostics', function (Blueprint $t) {
            $t->id();
            $t->string('app', 20);
            $t->unsignedBigInteger('user_id')->nullable()->index();
            $t->string('kind', 30);
            $t->string('app_version', 20)->nullable();
            $t->string('device', 120)->nullable();
            $t->text('message');
            $t->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_diagnostics');
    }
};
