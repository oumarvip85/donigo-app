<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InboxNotification extends Model
{
    protected $guarded = ['id'];

    protected $table = 'notifications_inbox';

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }
}
