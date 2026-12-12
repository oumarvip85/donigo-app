<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Jetons FCM des téléphones (une ligne par installation d'application). Création seule : aucune table existante modifiée.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_tokens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('app', 20); // sender, courier, company
            $t->string('token', 255)->unique();
            $t->string('platform', 20)->default('android');
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'app']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_tokens');
    }
};
