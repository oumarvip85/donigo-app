<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CodCollection extends Model
{
    protected $table = 'cod_collections';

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
        return ['collected_at' => 'datetime', 'remitted_at' => 'datetime', 'reconciled_at' => 'datetime'];
    }

    public function shipment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }
}
