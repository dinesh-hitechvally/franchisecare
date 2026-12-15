<?php

namespace App\Models;

use App\Enums\Role;
use App\Enums\TwoFactorDelivery;
use App\Enums\TwoFactorFrequency;
use App\Enums\TwoFactorType;
use App\Models\Concerns\Auditable;
use Database\Factories\UserFactory;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * @property Role $role
 * @property TwoFactorFrequency $two_factor_frequency
 * @property TwoFactorType|null $two_factor_preferred
 * @property TwoFactorDelivery $two_factor_delivery
 */
#[Fillable(['name', 'email', 'phone', 'job_title', 'password', 'company_id', 'role'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    use Auditable;
    use SoftDeletes;

    /** @use HasFactory<UserFactory> */
    use HasFactory;
    use \Laravel\Sanctum\HasApiTokens;
    use Notifiable;

    /** Matches the column default: someone created without a role is an admin. */
    protected $attributes = ['role' => 'ADMIN', 'two_factor_frequency' => 'ALWAYS', 'two_factor_delivery' => 'PREFERRED'];

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** Is this person's role the given one or a stronger one? */
    public function hasRole(Role $role): bool
    {
        return $this->role->atLeast($role);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'two_factor_frequency' => TwoFactorFrequency::class,
            'two_factor_preferred' => TwoFactorType::class,
            'two_factor_delivery' => TwoFactorDelivery::class,
        ];
    }
}
