<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Invoice extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(fn ($m) => $m->public_id ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    protected function casts(): array
    {
        return ['lines' => 'array', 'period_start' => 'date', 'period_end' => 'date', 'due_on' => 'date'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(DeliveryCompany::class, 'company_id');
    }
}
