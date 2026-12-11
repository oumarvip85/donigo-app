<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CourierPosition extends Model
{
    protected $table = 'courier_positions';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['recorded_at' => 'datetime', 'lat' => 'float', 'lng' => 'float'];
    }
}
