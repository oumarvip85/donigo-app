<?php

namespace App\Support;

use Laravel\Sanctum\PersonalAccessToken;

/**
 * Jetons des applications mobiles (Expéditeur « b: », Livreur « l: », Entreprise « d: ») : session persistante.
 * Aucune expiration : seule une déconnexion volontaire ou une révocation (mot de passe changé, compte
 * suspendu, accès retiré) y met fin, même après des mois sans ouvrir l'application.
 * Les jetons émis pour le web gardent leur durée courte.
 */
class MobileToken
{
    public static function isMobile(string $device): bool
    {
        $d = strtolower(trim($device));

        return $d !== '' && $d !== 'web';
    }

    /** null = jeton mobile sans expiration. */
    public static function expiry(string $device, int $webHours): ?\DateTimeInterface
    {
        return self::isMobile($device) ? null : now()->addHours($webHours);
    }

    public static function slide(mixed $token): void
    {
        // pas de jeton, déjà permanent, ou ancien jeton en sursis après rotation (10 min) : rien à faire
        if (! $token instanceof PersonalAccessToken || ! $token->expires_at || $token->expires_at->lt(now()->addMinutes(15))) {
            return;
        }
        $name = (string) $token->name;
        if (! preg_match('/^[bld]:(.*)$/', $name, $m) || ! self::isMobile($m[1])) {
            return;
        }
        // jeton mobile émis avant la session permanente : on retire son échéance
        $token->forceFill(['expires_at' => null])->save();
    }
}
