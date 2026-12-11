<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TourStop extends Model
{
    protected $table = 'tour_stops';

    protected $guarded = ['id'];

    public $timestamps = false;
}
