<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CourierProfile extends Model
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
        return ['available' => 'boolean', 'receives_offers' => 'boolean', 'work_zones' => 'array', 'marketplace_opt_in' => 'boolean', 'independent' => 'boolean', 'marketplace' => 'boolean', 'accepts_bookings' => 'boolean', 'restricted_at' => 'datetime', 'suspended_at' => 'datetime', 'approved_at' => 'datetime', 'marketplace_at' => 'datetime'];
    }

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function company(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(DeliveryCompany::class, 'company_id');
    }
}
