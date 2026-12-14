<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntegrationConfig extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'public_config' => 'array', 'last_test_at' => 'datetime', 'configured_at' => 'datetime'];
    }

    /** Secrets déchiffrés (tableau champ => valeur). Ancien format : chaîne unique sous « secret ». */
    public function secrets(): array
    {
        if (! $this->secret) {
            return [];
        }
        $d = json_decode($this->secret, true);

        return is_array($d) ? $d : ['secret' => $this->secret];
    }
}
