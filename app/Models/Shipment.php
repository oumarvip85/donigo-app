<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Shipment extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['pickup_code', 'delivery_otp_hash'];

    protected static function booted(): void
    {
        static::creating(fn ($m) => $m->public_id ??= (string) \Illuminate\Support\Str::uuid());
        // suivi en direct : étape, itinéraire et diffusion suivent le statut et le livreur attribué
        static::created(fn ($m) => $m->courier_id ? \App\Support\Tracking::hook($m) : null);
        static::updated(fn ($m) => $m->wasChanged(['status', 'courier_id']) ? \App\Support\Tracking::hook($m) : null);
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }
    protected function casts(): array
    {
        return ['snapshot' => 'array', 'due_at' => 'datetime', 'collected_at' => 'datetime', 'delivered_at' => 'datetime', 'incident_open' => 'boolean',
            // coordonnées décimales : JSON numérique (MySQL renvoie des chaînes)
            'origin_lat' => 'float', 'origin_lng' => 'float', 'dest_lat' => 'float', 'dest_lng' => 'float'];
    }

    public function serviceLevel(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ServiceLevel::class);
    }

    public function company(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(DeliveryCompany::class, 'company_id');
    }

    public function courier(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(CourierProfile::class, 'courier_id');
    }

    public function events(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ShipmentEvent::class)->orderBy('occurred_at');
    }
}
