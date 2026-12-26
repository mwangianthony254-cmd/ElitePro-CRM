<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use Audited, HasFactory, Notifiable, SoftDeletes;

    protected $guarded = [];

    protected $attributes = ['active' => true];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'active' => 'boolean',
            'password' => 'hashed',
        ];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** The next person up the reporting line. */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reports_to')->select('id', 'name');
    }

    public function consultant(): HasOne
    {
        return $this->hasOne(Consultant::class);
    }

    public function permissionKeys(): array
    {
        return $this->role?->permissions->pluck('key')->all() ?? [];
    }

    public function hasPermission(string $key): bool
    {
        return $this->active && in_array($key, $this->permissionKeys(), true);
    }

    public function mustSetUpTwoFactor(): bool
    {
        return config('sak.enforce_two_factor')
            && $this->role?->requires_two_factor
            && ! $this->two_factor_confirmed_at;
    }
}
