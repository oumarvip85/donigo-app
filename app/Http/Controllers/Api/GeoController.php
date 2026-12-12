<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Geo;
use App\Support\GeoException;
use App\Support\Platform;
use Illuminate\Http\Request;

/** Adresses en Côte d'Ivoire pour les applications : carte, suggestions en direct, adresse d'un point GPS. */
class GeoController extends Controller
{
    public function config(Request $r)
    {
        $r->validate(['platform' => 'nullable|in:android,ios,web']);

        return response()->json(['data' => Geo::clientConfig($r->input('platform', 'android'))]);
    }

    public function suggest(Request $r)
    {
        $v = $r->validate(['q' => 'required|string|min:2|max:120', 'lat' => 'nullable|numeric|between:-90,90', 'lng' => 'nullable|numeric|between:-180,180', 'session' => 'nullable|string|max:64']);

        return $this->run(fn () => Geo::suggest(trim($v['q']), isset($v['lat']) ? (float) $v['lat'] : null, isset($v['lng']) ? (float) $v['lng'] : null, $v['session'] ?? null));
    }

    public function place(Request $r)
    {
        $v = $r->validate(['id' => 'required|string|max:300', 'session' => 'nullable|string|max:64']);

        return $this->run(fn () => Geo::place($v['id'], $v['session'] ?? null));
    }

    public function reverse(Request $r)
    {
        $v = $r->validate(['lat' => 'required|numeric|between:-90,90', 'lng' => 'required|numeric|between:-180,180']);

        return $this->run(fn () => Geo::reverse((float) $v['lat'], (float) $v['lng']));
    }

    public function route(Request $r)
    {
        $c = 'required|numeric';
        $v = $r->validate(['from_lat' => $c.'|between:-90,90', 'from_lng' => $c.'|between:-180,180', 'to_lat' => $c.'|between:-90,90', 'to_lng' => $c.'|between:-180,180']);

        return $this->run(fn () => Geo::route((float) $v['from_lat'], (float) $v['from_lng'], (float) $v['to_lat'], (float) $v['to_lng']));
    }

    private function run(callable $f)
    {
        try {
            return response()->json(['data' => $f()]);
        } catch (GeoException $e) {
            return Platform::error($e->errorCode, $e->getMessage(), $e->status);
        }
    }
}
