<?php

namespace App\Support;

use Laravel\Sanctum\PersonalAccessToken;

/**
 * Jetons des applications mobiles (Expéditeur « b: », Livreur « l: », Entreprise « d: ») : session persistante.
 * Durée longue et glissante (prolongée à l'usage) : seule une déconnexion volontaire, une révocation
 * (mot de passe changé, compte suspendu, accès retiré) ou 365 jours sans ouvrir l'application y mettent fin.
 * Les jetons émis pour le web gardent leur durée courte.
 */
class MobileToken
{
    public const DAYS = 365;

    /** Prolongation au plus une fois par jour (évite une écriture à chaque requête). */
    private const SLIDE_AFTER_HOURS = 24;

    public static function isMobile(string $device): bool
    {
        $d = strtolower(trim($device));

        return $d !== '' && $d !== 'web';
    }

    public static function expiry(string $device, int $webHours): \DateTimeInterface
    {
        return self::isMobile($device) ? now()->addDays(self::DAYS) : now()->addHours($webHours);
    }

    public static function slide(mixed $token): void
    {
        if (! $token instanceof PersonalAccessToken || ! $token->expires_at) {
            return;
        }
        $name = (string) $token->name;
        if (! preg_match('/^[bld]:(.*)$/', $name, $m) || ! self::isMobile($m[1])) {
            return;
        }
        if ($token->expires_at->lt(now()->addDays(self::DAYS)->subHours(self::SLIDE_AFTER_HOURS))) {
            $token->forceFill(['expires_at' => now()->addDays(self::DAYS)])->save();
        }
    }
}
