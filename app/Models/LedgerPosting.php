<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LedgerPosting extends Model
{
    protected $guarded = ['id'];
    public $timestamps = false;

    public function account(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }
}
