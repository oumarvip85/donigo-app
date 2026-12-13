<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MinPriceRule extends Model
{
    protected $fillable = ['from_km', 'to_km', 'price_xof', 'vehicles'];

    protected $casts = ['vehicles' => 'array', 'from_km' => 'integer', 'to_km' => 'integer', 'price_xof' => 'integer'];
}
