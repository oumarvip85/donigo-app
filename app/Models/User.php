<?php

namespace App\Models;

use App\Support\Rbac;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $guarded = ['id'];

    protected $hidden = ['password', 'remember_token', 'totp_secret', 'recovery_codes'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'totp_secret' => 'encrypted',
            'recovery_codes' => 'encrypted:array',
            'totp_confirmed_at' => 'datetime',
            'locked_until' => 'datetime',
            'preferences' => 'array',
            'phone_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (User $u) => $u->public_id ??= (string) Str::uuid());
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    public function platformMembership(): ?Membership
    {
        return $this->memberships()->where('scope', 'platform')->where('status', 'active')->with('role')->first();
    }

    /** Permissions actives pour une portée (platform, tenant:<id>, merchant:<id>). */
    public function permissionsFor(string $scope, ?int $scopeId = null): array
    {
        return Rbac::permissionsOf($this, $scope, $scopeId);
    }

    public function hasPlatformPermission(string $perm): bool
    {
        return in_array($perm, $this->permissionsFor('platform'), true);
    }

    public function maskedEmail(): string
    {
        [$a, $d] = array_pad(explode('@', $this->email, 2), 2, '');

        return mb_substr($a, 0, 2).'***@'.$d;
    }

    public function courierProfile(): HasOne
    {
        return $this->hasOne(CourierProfile::class);
    }
}
