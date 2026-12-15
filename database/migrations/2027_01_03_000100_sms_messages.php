<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ajout seul (non destructif) : journal des SMS envoyés (numéro masqué, aucun texte ni code). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_messages', function (Blueprint $t) {
            $t->id();
            $t->string('purpose', 40);
            $t->string('to_masked', 30);
            $t->string('provider', 20)->nullable();
            $t->string('status', 12);
            $t->string('provider_id', 120)->nullable();
            $t->string('error', 250)->nullable();
            $t->timestamps();
            $t->index(['purpose', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');
    }
};
