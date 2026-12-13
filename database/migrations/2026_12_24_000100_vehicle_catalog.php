<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

// D51 : types de véhicules (image) et prix minimum par distance gérés par le super administrateur.
// Tables nouvelles uniquement (aucune donnée existante modifiée) ; reprise une seule fois des valeurs en vigueur.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicle_types', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('label', 60);
            $t->string('image_path')->nullable();
            $t->unsignedInteger('image_version')->default(1);
            $t->string('parcel_size', 10)->default('small');
            $t->json('required_docs')->nullable();
            $t->boolean('shipper_visible')->default(true);
            $t->boolean('active')->default(true);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
        });
        Schema::create('min_price_rules', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('from_km');
            $t->unsignedInteger('to_km')->nullable();
            $t->unsignedInteger('price_xof');
            $t->json('vehicles');
            $t->timestamps();
        });

        $now = now();
        $types = [
            ['foot', 'À pied', 'small', ['identity'], false], ['bike', 'Vélo', 'small', ['identity'], true], ['moto', 'Moto', 'small', ['identity', 'license', 'insurance', 'vehicle'], true],
            ['car', 'Voiture', 'medium', ['identity', 'license', 'insurance', 'vehicle'], true], ['van', 'Camionnette', 'large', ['identity', 'license', 'insurance', 'vehicle'], true],
        ];
        foreach ($types as $i => [$code, $label, $size, $docs, $shipper]) {
            $src = database_path('data/vehicles/'.$code.'.png');
            $path = null;
            if (is_file($src)) {
                $path = 'vehicle-types/'.$code.'-1.png';
                Storage::disk('local')->put($path, file_get_contents($src));
            }
            DB::table('vehicle_types')->insert(['code' => $code, 'label' => $label, 'image_path' => $path, 'parcel_size' => $size, 'required_docs' => json_encode($docs),
                'shipper_visible' => $shipper, 'active' => true, 'sort' => $i * 10, 'created_at' => $now, 'updated_at' => $now]);
        }
        $all = json_encode(['foot', 'bike', 'moto', 'car', 'van']);
        foreach ([[1, 5, 800], [6, 10, 1000], [11, 20, 1500], [21, null, 2000]] as [$a, $b, $p]) {
            DB::table('min_price_rules')->insert(['from_km' => $a, 'to_km' => $b, 'price_xof' => $p, 'vehicles' => $all, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('min_price_rules');
        Schema::dropIfExists('vehicle_types');
    }
};
