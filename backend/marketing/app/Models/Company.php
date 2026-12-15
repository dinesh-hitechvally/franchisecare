<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Company extends Model
{
    use Auditable;
    use SoftDeletes;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['settings' => 'encrypted:array'];
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    /** Read a nested setting, e.g. setting('sms.twilio_sid'). */
    public function setting(string $key, $default = null)
    {
        return data_get($this->settings ?? [], $key, $default);
    }
}
