<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ShipmentBatch extends Model
{
    protected $table = 'shipment_batches';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(fn ($m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['quote' => 'array', 'quote_expires_at' => 'datetime', 'confirmed_at' => 'datetime', 'slot_date' => 'date'];
    }
}
