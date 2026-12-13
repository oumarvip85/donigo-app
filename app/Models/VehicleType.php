<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VehicleType extends Model
{
    protected $fillable = ['code', 'label', 'image_path', 'image_version', 'parcel_size', 'required_docs', 'shipper_visible', 'active', 'sort'];

    protected $casts = ['required_docs' => 'array', 'shipper_visible' => 'boolean', 'active' => 'boolean', 'image_version' => 'integer', 'sort' => 'integer'];
}
