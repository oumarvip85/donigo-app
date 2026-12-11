<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShipmentDraft extends Model
{
    protected $table = 'shipment_drafts';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(fn ($m) => $m->public_id ??= (string) \Illuminate\Support\Str::uuid());
    }

    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}
