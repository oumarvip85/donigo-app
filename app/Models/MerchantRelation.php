<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MerchantRelation extends Model
{
    protected $table = 'merchant_relations';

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
        return ['approved_at' => 'datetime', 'suspended_at' => 'datetime'];
    }

    public function company(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(DeliveryCompany::class, 'company_id');
    }

    public function merchant(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(MerchantOrganization::class, 'merchant_id');
    }
}
