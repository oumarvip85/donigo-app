<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClaimEvent extends Model
{
    protected $table = 'claim_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['visible_to_owner' => 'boolean'];
    }
}
