<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** Demande ouverte d'un expéditeur (place de marché, D26). */
class DeliveryRequest extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(fn ($m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['scheduled_at' => 'datetime', 'next_wave_at' => 'datetime', 'expires_at' => 'datetime', 'fragile' => 'boolean', 'reminders_sent' => 'array', 'station' => 'array',
            'pickup_lat' => 'float', 'pickup_lng' => 'float', 'dropoff_lat' => 'float', 'dropoff_lng' => 'float'];
    }

    public function offers(): HasMany
    {
        return $this->hasMany(RequestOffer::class, 'request_id');
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }
}
