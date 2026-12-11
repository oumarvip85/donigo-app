<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Plan extends Model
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
    protected function casts(): array { return ['archived_at' => 'datetime']; }

    public function versions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PlanVersion::class);
    }

    public function current(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(PlanVersion::class)->latestOfMany('version');
    }
}
