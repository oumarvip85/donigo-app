<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AppConfig;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Configuration publique lue par les applications mobiles au démarrage, au retour au premier plan et toutes les 5 minutes.
 * Avec un jeton valide, elle est calculée pour l'utilisateur (fonctions en essai et maintenance des comptes de test).
 */
class AppConfigController extends Controller
{
    public function show(Request $r, string $app)
    {
        return response()->json(['data' => AppConfig::forApp($app, $this->user($r))])->header('Cache-Control', 'no-store');
    }

    private function user(Request $r): ?User
    {
        $t = $r->bearerToken() ? PersonalAccessToken::findToken($r->bearerToken()) : null;
        $u = $t?->tokenable;
        if (! $u instanceof User || $u->status !== 'active' || ($t->expires_at && $t->expires_at->isPast())) {
            return null;
        }

        return $u;
    }
}
