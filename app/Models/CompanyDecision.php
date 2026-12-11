<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyDecision extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array { return ['checklist' => 'array']; }

    public function actor(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
