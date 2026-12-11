<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayoutAccount extends Model
{
    protected $table = 'payout_accounts';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['account_encrypted' => 'encrypted', 'verified_at' => 'datetime', 'active' => 'boolean'];
    }
}
