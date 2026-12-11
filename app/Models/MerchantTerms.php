<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MerchantTerms extends Model
{
    protected $table = 'merchant_terms';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['services' => 'array', 'required_documents' => 'array', 'cod_enabled' => 'boolean', 'approved_at' => 'datetime'];
    }
}
