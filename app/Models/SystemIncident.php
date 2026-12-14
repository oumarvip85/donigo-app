<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SystemIncident extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'resolved_at' => 'datetime'];
    }
}
