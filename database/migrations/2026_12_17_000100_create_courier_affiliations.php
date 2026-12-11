<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// D43 : livreurs approuvés par la plateforme ; une entreprise invite un livreur approuvé, qui accepte (une entreprise à la fois).
// D44 : colis des particuliers = autorisation de l'entreprise (marketplace) + accord du livreur (marketplace_opt_in).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courier_profiles', function (Blueprint $t) {
            $t->boolean('marketplace_opt_in')->default(false)->after('marketplace');
        });
        // Continuité : les livreurs qui recevaient déjà les demandes ouvertes gardent cet accord.
        DB::table('courier_profiles')->where('marketplace', true)->update(['marketplace_opt_in' => true]);

        // Anciennes invitations e-mail de livreurs (création de compte par l'entreprise) : remplacées par l'inscription dans l'application.
        DB::table('invitations')->where('scope', 'courier')->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);

        Schema::create('courier_affiliations', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('courier_id')->constrained('courier_profiles')->restrictOnDelete();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->string('status', 20)->index(); // pending, accepted, declined, cancelled
            $t->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('expires_at');
            $t->timestamp('responded_at')->nullable();
            $t->timestamps();
            $t->index(['courier_id', 'status']);
            $t->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_affiliations');
        Schema::table('courier_profiles', fn (Blueprint $t) => $t->dropColumn('marketplace_opt_in'));
    }
};
