<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntegrationConfig extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['secret'];
    protected function casts(): array { return ['secret' => 'encrypted', 'last_test_at' => 'datetime']; }
}
