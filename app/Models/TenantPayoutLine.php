<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TenantPayoutLine extends Model
{
    protected $table = 'tenant_payout_lines';

    protected $guarded = ['id'];

    public $timestamps = false;

    public function payout(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(TenantPayout::class, 'payout_id');
    }
}
