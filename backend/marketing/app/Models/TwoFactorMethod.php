<?php

namespace App\Models;

use App\Enums\TwoFactorType;
use Illuminate\Database\Eloquent\Model;

/**
 * One way a user proves it is them after the password (an authenticator app, an email code or an SMS code).
 *
 * @property TwoFactorType $type
 */
class TwoFactorMethod extends Model
{
    protected $guarded = ['id', 'user_id'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['type' => TwoFactorType::class, 'secret' => 'encrypted', 'confirmed_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeConfirmed($query)
    {
        return $query->whereNotNull('confirmed_at');
    }
}
