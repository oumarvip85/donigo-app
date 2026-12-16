<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Platform;
use App\Support\PublicTracking;

/** Suivi du destinataire : lien secret, sans compte. Réponse identique pour un lien inconnu, révoqué ou expiré. */
class PublicTrackingController extends Controller
{
    public function show(string $token)
    {
        $v = PublicTracking::view($token);
        if (! $v) {
            return Platform::error('not_found', 'Lien de suivi invalide ou expiré. Demandez un nouveau lien à l’expéditeur.', 404)->header('X-Robots-Tag', 'noindex');
        }

        return response()->json(['data' => $v])->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }
}
