<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TenantPayoutLine extends Model
{
    protected $table = 'tenant_payout_lines';

    protected $guarded = ['id'];

    public $timestamps = false;
}
