<?php

namespace App\Http\Middleware;

use App\Support\AppConfig;
use Closure;
use Illuminate\Http\Request;

/** Fonction activable depuis la console : feature:clé (refus 403 feature_disabled). Avec « mobile », appliqué seulement à l'API mobile. */
class RequireFeature
{
    public function handle(Request $r, Closure $next, string $key, ?string $scope = null)
    {
        if ($scope !== 'mobile' || $r->is('api/v1/mobile/*')) {
            AppConfig::require($key);
        }

        return $next($r);
    }
}
