<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suivi en direct d'une mission (nouvelle table, aucune donnée existante modifiée) :
 * une ligne par expédition attribuée = dernier état connu (position, étape, itinéraire en cours, progression).
 * Pas d'historique des points : les positions horodatées restent dans courier_positions (dispatch existant).
 * rt_key : identifiant aléatoire du flux temps réel, renouvelé à chaque réattribution (l'ancien flux devient illisible).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tracking_states', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shipment_id')->unique()->constrained('shipments')->cascadeOnDelete();
            $t->unsignedBigInteger('courier_id')->index();
            $t->string('rt_key', 40)->unique();
            $t->unsignedInteger('epoch')->default(1);
            $t->string('leg', 12)->nullable();          // pickup | dropoff | return
            $t->unsignedInteger('leg_version')->default(0);
            $t->unsignedInteger('status_version')->default(0);
            // dernier fix GPS accepté
            $t->string('stream', 40)->nullable();
            $t->unsignedBigInteger('seq')->nullable();
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lng', 10, 7)->nullable();
            $t->float('accuracy_m')->nullable();
            $t->float('speed_mps')->nullable();
            $t->float('bearing_deg')->nullable();
            $t->string('quality', 16)->nullable();      // good | low | approximate | suspect
            $t->timestamp('captured_at', 3)->nullable();
            $t->timestamp('received_at', 3)->nullable()->index();
            // itinéraire routier de l'étape (état courant uniquement, remplacé à chaque recalcul)
            $t->unsignedInteger('route_version')->default(0);
            $t->string('route_leg', 12)->nullable();
            $t->unsignedInteger('route_leg_version')->nullable();
            $t->mediumText('route_polyline')->nullable();
            $t->unsignedInteger('route_distance_m')->nullable();
            $t->unsignedInteger('route_duration_s')->nullable();
            $t->string('route_source', 20)->nullable();
            $t->string('route_error', 40)->nullable();
            $t->timestamp('route_computed_at')->nullable();
            $t->unsignedInteger('route_index')->default(0);
            $t->unsignedTinyInteger('off_route')->default(0);
            // progression estimée le long de l'itinéraire
            $t->unsignedInteger('remaining_m')->nullable();
            $t->unsignedInteger('remaining_s')->nullable();
            $t->timestamp('progress_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tracking_states');
    }
};
