<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A browser trusted to skip the second step for a while.
 *
 * @property Carbon $verified_at
 * @property Carbon|null $last_used_at
 */
class TwoFactorDevice extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id', 'user_id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime', 'last_used_at' => 'datetime'];
    }
}
