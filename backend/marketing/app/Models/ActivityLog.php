<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ActivityLog extends Model
{
    use BelongsToCompany;
    use SoftDeletes;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];
}
