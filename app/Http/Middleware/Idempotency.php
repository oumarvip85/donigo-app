<?php

namespace App\Http\Middleware;

use App\Support\Platform;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Rejoue la réponse d'une requête d'écriture déjà traitée avec la même Idempotency-Key. */
class Idempotency
{
    public function handle(Request $request, Closure $next)
    {
        $key = $request->header('Idempotency-Key');
        if (! $key || $request->isMethodSafe()) {
            return $next($request);
        }
        if (! preg_match('/^[A-Za-z0-9\-_]{8,120}$/', $key)) {
            return Platform::error('invalid_idempotency_key', 'Clé d\'idempotence invalide.', 422);
        }
        $route = $request->method().' '.$request->path();
        $hash = hash('sha256', json_encode($request->except(['_token'])));
        $uid = $request->user()?->id ?? ($request->bearerToken() ? Auth::guard('sanctum')->user()?->id : null);
        $prev = DB::table('idempotency_records')->where(['key' => $key, 'user_id' => $uid, 'route' => $route])->first();
        if ($prev) {
            if ($prev->request_hash !== $hash) {
                return Platform::error('idempotency_conflict', 'Cette clé a déjà servi pour une autre requête.', 409);
            }

            return response($prev->response, $prev->status_code)->header('Content-Type', 'application/json')->header('Idempotent-Replayed', 'true');
        }
        $response = $next($request);
        if ($response->getStatusCode() < 500 && str_contains((string) $response->headers->get('Content-Type'), 'json')) {
            DB::table('idempotency_records')->insertOrIgnore([
                'key' => $key, 'user_id' => $uid, 'route' => $route, 'request_hash' => $hash,
                'status_code' => $response->getStatusCode(), 'response' => $response->getContent(), 'created_at' => now(),
            ]);
        }

        return $response;
    }
}
