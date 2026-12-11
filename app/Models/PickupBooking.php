<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PickupBooking extends Model
{
    protected $table = 'pickup_bookings';

    protected $guarded = ['id'];


    protected function casts(): array
    {
        return ['slot_date' => 'date'];
    }
}
