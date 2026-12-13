<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\OfferPush;
use Illuminate\Http\Request;

/** Accusé de sonnerie envoyé par l'application livreur à la réception d'un push (sans session : clé signée propre à l'envoi). */
class PushAckController extends Controller
{
    public function store(Request $r)
    {
        $d = $r->validate(['attempt' => 'required|integer|min:1', 'ack' => 'required|string|size:32', 'state' => 'required|string|max:200']);
        if (! OfferPush::ack((int) $d['attempt'], $d['ack'], $d['state'])) {
            return response()->json(['ok' => false], 404);
        }

        return response()->json(['ok' => true]);
    }
}
