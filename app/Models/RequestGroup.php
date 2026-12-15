<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** Envoi groupé : plusieurs demandes (une par colis) diffusées et attribuées ensemble à un seul livreur. */
class RequestGroup extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(fn ($m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['stop_order' => 'array'];
    }

    public function requests(): HasMany
    {
        return $this->hasMany(DeliveryRequest::class, 'group_id')->orderBy('group_position');
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }
}
