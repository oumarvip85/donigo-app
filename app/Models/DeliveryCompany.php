<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliveryCompany extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(fn ($m) => $m->public_id ??= (string) \Illuminate\Support\Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }
    protected function casts(): array
    {
        return ['zones' => 'array', 'checklist' => 'array', 'suspension' => 'array', 'submitted_at' => 'datetime', 'approved_at' => 'datetime', 'suspended_at' => 'datetime'];
    }

    public function documents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CompanyDocument::class, 'company_id');
    }

    public function decisions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CompanyDecision::class, 'company_id')->latest('id');
    }

    public function planVersion(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(PlanVersion::class);
    }

    public function couriers(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CourierProfile::class, 'company_id');
    }

    public function shipments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Shipment::class, 'company_id');
    }
}
