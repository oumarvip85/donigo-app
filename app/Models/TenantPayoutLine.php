<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantPayoutLine extends Model
{
    protected $table = 'tenant_payout_lines';

    protected $guarded = ['id'];

    public $timestamps = false;

    public function payout(): BelongsTo
    {
        return $this->belongsTo(TenantPayout::class, 'payout_id');
    }
}
