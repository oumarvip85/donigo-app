<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Envoi push d'une offre (ou d'un test) vers une installation : statut FCM, jamais une preuve de réception. */
class PushAttempt extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['next_attempt_at' => 'datetime', 'expires_at' => 'datetime', 'send_started_at' => 'datetime', 'fcm_accepted_at' => 'datetime', 'opened_at' => 'datetime', 'received_at' => 'datetime', 'rang_at' => 'datetime'];
    }

    public function token(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(DeviceToken::class, 'device_token_id');
    }

    public function offer(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(RequestOffer::class, 'request_offer_id');
    }
}
