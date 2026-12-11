<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShipperRestriction extends Model
{
    protected $table = 'shipper_restrictions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'lifted_at' => 'datetime'];
    }
}
