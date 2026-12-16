<?php

namespace App\Http\Middleware;

use App\Support\AppConfig;
use App\Support\Platform;
use Closure;
use Illuminate\Http\Request;

/**
 * Accès des applications mobiles (appgate:expediteur|livreur|entreprise), après l'authentification :
 * maintenance (503, comptes de test exemptés) puis version minimale (426 : l'application envoie X-App-Build ;
 * sans numéro, version antérieure à ce contrôle, donc refusée dès qu'un minimum est fixé).
 * Déconnexion, renouvellement du jeton et appareils restent possibles.
 */
class AppGate
{
    public function handle(Request $r, Closure $next, string $app)
    {
        if (preg_match('#(logout|token/refresh|devices)$#', $r->path())) {
            return $next($r);
        }
        if ($m = AppConfig::maintenance($app, $r->user())) {
            return Platform::error('maintenance', $m['message'], 503);
        }
        $u = AppConfig::update($app);
        if ($u['min_build'] > 0 && (int) $r->header('X-App-Build', '0') < $u['min_build']) {
            return Platform::error('update_required', $u['message'] ?: 'Une nouvelle version de l’application est nécessaire. Téléchargez-la sur donigo.prix2gros.fr/telechargement.', 426);
        }

        return $next($r);
    }
}
