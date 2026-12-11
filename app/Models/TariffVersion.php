<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TariffVersion extends Model
{
    protected $table = 'tariff_versions';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['effective_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
