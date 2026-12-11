<?php

namespace App\Support;

use App\Mail\VerificationCodeMail;
use App\Models\User;
use App\Models\VerificationCode;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/** Codes à usage unique hachés, 10 minutes, 5 essais, renvoi temporisé (60 s) et plafonné (5/heure). */
class Otp
{
    public const TTL = 10;

    public static function send(User $u, string $purpose): array
    {
        $last = VerificationCode::where(['user_id' => $u->id, 'purpose' => $purpose])->latest('id')->first();
        if ($last && $last->created_at->gt(now()->subSeconds(60))) {
            throw new DomainError('resend_too_soon', 'Patientez avant de demander un nouveau code.', 429);
        }
        if (VerificationCode::where(['user_id' => $u->id, 'purpose' => $purpose])->where('created_at', '>', now()->subHour())->count() >= 5) {
            throw new DomainError('rate_limited', 'Trop de codes demandés. Réessayez dans une heure.', 429);
        }
        VerificationCode::where(['user_id' => $u->id, 'purpose' => $purpose])->whereNull('consumed_at')->update(['consumed_at' => now()]);
        $code = (string) random_int(100000, 999999);
        VerificationCode::create(['user_id' => $u->id, 'purpose' => $purpose, 'channel' => 'email', 'code_hash' => Hash::make($code), 'expires_at' => now()->addMinutes(self::TTL)]);
        try {
            Mail::to($u->email)->send(new VerificationCodeMail($code, $purpose));
        } catch (\Throwable $e) {
            report($e);
            throw new DomainError('channel_unavailable', 'Envoi du code impossible pour le moment. Réessayez.', 503);
        }

        return ['channel' => 'email', 'destination' => Platform::mask($u->email), 'expires_in' => self::TTL * 60, 'resend_in' => 60];
    }

    public static function check(User $u, string $purpose, string $code): void
    {
        $row = VerificationCode::where(['user_id' => $u->id, 'purpose' => $purpose])->whereNull('consumed_at')->latest('id')->first();
        if (! $row || $row->expires_at->isPast()) {
            throw DomainError::rule('code_expired', 'Code expiré : demandez-en un nouveau.');
        }
        if ($row->attempts >= 5) {
            $row->update(['consumed_at' => now()]);
            throw DomainError::rule('code_locked', 'Trop d\'essais : demandez un nouveau code.');
        }
        if (! Hash::check($code, $row->code_hash)) {
            $row->increment('attempts');
            throw new DomainError('code_invalid', 'Code incorrect.', 422);
        }
        $row->update(['consumed_at' => now()]);
    }
}
