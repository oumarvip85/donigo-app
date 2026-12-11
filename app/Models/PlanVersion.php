<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlanVersion extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array { return ['limits' => 'array', 'features' => 'array', 'visible' => 'boolean']; }

    public function plan(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
