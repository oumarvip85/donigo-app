<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ShipmentMessage extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(fn ($m) => $m->public_id ??= (string) Str::uuid());
    }

    protected $hidden = ['attachment_path'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }
}
