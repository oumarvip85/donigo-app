<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BatchLine extends Model
{
    protected $table = 'batch_lines';

    protected $guarded = ['id'];


    protected function casts(): array
    {
        return ['data' => 'array', 'errors' => 'array'];
    }
}
