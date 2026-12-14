<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ShipmentDraft extends Model
{
    protected $table = 'shipment_drafts';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(fn ($m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}
