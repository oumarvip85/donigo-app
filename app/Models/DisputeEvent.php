<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DisputeEvent extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array { return ['internal' => 'boolean']; }

    public function actor(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
