<?php

namespace App\Models;

use App\Casts\Upper;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class WorkflowRun extends Model
{
    use BelongsToCompany;
    use SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => Upper::class, 'next_run_at' => 'datetime', 'locked_until' => 'datetime', 'started_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function workflow()
    {
        return $this->belongsTo(Workflow::class);
    }

    public function person()
    {
        return $this->belongsTo(Person::class);
    }
}
