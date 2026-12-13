<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\VehicleType;
use App\Support\Vehicles;
use Illuminate\Support\Facades\Storage;

/** D51 : catalogue public des véhicules actifs et leurs images (aucune donnée personnelle). */
class VehicleTypeController extends Controller
{
    public function index()
    {
        return response()->json(['data' => Vehicles::active(), 'shipper' => Vehicles::codes(true)]);
    }

    public function image(string $code)
    {
        $v = VehicleType::where('code', $code)->first();
        abort_if(! $v || ! $v->image_path || ! Storage::disk('local')->exists($v->image_path), 404);

        return response()->file(Storage::disk('local')->path($v->image_path), ['Cache-Control' => 'public, max-age=86400', 'X-Content-Type-Options' => 'nosniff']);
    }
}
