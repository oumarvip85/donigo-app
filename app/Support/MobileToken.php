<?php

namespace App\Support;

use Laravel\Sanctum\PersonalAccessToken;

/**
 * Jetons des applications mobiles (Expéditeur « b: », Livreur « l: », Entreprise « d: ») : session durable.
 * Jeton opaque Sanctum (empreinte SHA-256 en base, révocable), conservé dans le coffre Android Keystore.
 * Fenêtre d'inactivité glissante (donigo.mobile_session_idle_days, 90 j par défaut) renouvelée par le serveur
 * à l'usage : un utilisateur actif n'est jamais déconnecté ; aucune rotation côté application (pas de rotation
 * concurrente ni de réponse perdue). Fin de session : déconnexion volontaire, révocation (mot de passe changé,
 * compte suspendu, accès retiré) ou inactivité totale au-delà de la fenêtre. Jetons « web » : durée courte inchangée.
 */
class MobileToken
{
    public static function idleDays(): int
    {
        return max(7, (int) config('donigo.mobile_session_idle_days', 90));
    }

    public static function isMobile(string $device): bool
    {
        $d = strtolower(trim($device));

        return $d !== '' && $d !== 'web';
    }

    public static function expiry(string $device, int $webHours): \DateTimeInterface
    {
        return self::isMobile($device) ? now()->addDays(self::idleDays()) : now()->addHours($webHours);
    }

    /** Renouvelle la fenêtre d'inactivité d'un jeton mobile (au plus une écriture par jour). */
    public static function slide(mixed $token): void
    {
        if (! $token instanceof PersonalAccessToken) {
            return;
        }
        if (! preg_match('/^[bld]:(.*)$/', (string) $token->name, $m) || ! self::isMobile($m[1])) {
            return;
        }
        // ancien jeton en sursis de 10 min après une rotation : jamais prolongé
        if ($token->expires_at && $token->expires_at->lt(now()->addMinutes(15))) {
            return;
        }
        $target = now()->addDays(self::idleDays());
        if (! $token->expires_at || $token->expires_at->lt($target->copy()->subDay())) {
            $token->forceFill(['expires_at' => $target])->save();
        }
    }
}
