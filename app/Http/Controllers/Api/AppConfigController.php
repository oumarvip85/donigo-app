<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AppConfig;

/** Configuration publique lue par les applications mobiles au démarrage, au retour au premier plan et toutes les 5 minutes. */
class AppConfigController extends Controller
{
    public function show(string $app)
    {
        return response()->json(['data' => AppConfig::forApp($app)])->header('Cache-Control', 'no-store');
    }
}
