<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LedgerEntry extends Model
{
    protected $guarded = ['id'];
    public const UPDATED_AT = null;
    protected function casts(): array { return ['occurred_at' => 'datetime']; }

    public function postings(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(LedgerPosting::class, 'entry_id');
    }
}
