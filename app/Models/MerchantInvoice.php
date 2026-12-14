<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class MerchantInvoice extends Model
{
    protected $table = 'merchant_invoices';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(fn ($m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['lines' => 'array', 'issuer' => 'array', 'billing' => 'array', 'paid_at' => 'datetime', 'period_start' => 'date', 'period_end' => 'date', 'due_on' => 'date'];
    }
}
