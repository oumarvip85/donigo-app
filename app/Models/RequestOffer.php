<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Proposition d'une demande ouverte à un livreur ; contre-offre éventuelle. */
class RequestOffer extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(fn ($m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'responded_at' => 'datetime', 'counter_prices' => 'array'];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(DeliveryRequest::class, 'request_id');
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(CourierProfile::class, 'courier_id');
    }
}
