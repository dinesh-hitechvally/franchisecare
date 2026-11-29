<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AutomationHistory extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected $table = 'automation_history';

    const UPDATED_AT = null;

    protected $guarded = ['id'];

    public function workflow()
    {
        return $this->belongsTo(Workflow::class);
    }

    public function person()
    {
        return $this->belongsTo(Person::class);
    }
}
