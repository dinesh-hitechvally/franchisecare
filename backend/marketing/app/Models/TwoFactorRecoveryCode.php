<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A one-time code for signing in without the usual second step. Only its hash is stored. */
class TwoFactorRecoveryCode extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return ['used_at' => 'datetime'];
    }
}
