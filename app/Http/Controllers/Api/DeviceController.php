<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use App\Support\Push;
use Illuminate\Http\Request;

/** Enregistrement des téléphones pour les notifications push (applications expéditeur, livreur, entreprise). */
class DeviceController extends Controller
{
    public function store(Request $r, string $app)
    {
        $d = $r->validate(['token' => 'required|string|min:20|max:255', 'platform' => 'nullable|in:android,ios', 'app_version' => 'nullable|string|max:20', 'notifications_allowed' => 'nullable|boolean',
            'ring' => 'nullable|in:native', 'channel_state' => 'nullable|string|max:160']);
        // Un même téléphone change de compte : le jeton suit le dernier utilisateur connecté (réassociation atomique).
        DeviceToken::updateOrCreate(['token' => $d['token']], ['user_id' => $r->user()->id, 'app' => $app, 'platform' => $d['platform'] ?? 'android', 'last_seen_at' => now()]
            + array_filter(['app_version' => $d['app_version'] ?? null, 'notifications_allowed' => $d['notifications_allowed'] ?? null, 'ring' => $d['ring'] ?? null,
                'channel_state' => $d['channel_state'] ?? null], fn ($v) => $v !== null));
        DeviceToken::where('user_id', $r->user()->id)->where('app', $app)->orderByDesc('last_seen_at')->skip(5)->take(50)->get()->each->delete();

        return response()->json(['ok' => true, 'push' => Push::enabled()]);
    }

    public function destroy(Request $r, string $app)
    {
        $d = $r->validate(['token' => 'required|string|max:255']);
        DeviceToken::where('token', $d['token'])->where('user_id', $r->user()->id)->delete();

        return response()->json(['ok' => true]);
    }
}
