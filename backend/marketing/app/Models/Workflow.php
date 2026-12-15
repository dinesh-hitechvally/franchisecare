<?php

namespace App\Models;

use App\Casts\Upper;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Workflow extends Model
{
    use Auditable;
    use BelongsToCompany;
    use SoftDeletes;

    protected $guarded = ['id', 'company_id', 'status'];

    protected function casts(): array
    {
        return ['status' => Upper::class, 'trigger_config' => 'array', 'steps' => 'array'];
    }

    public function runs()
    {
        return $this->hasMany(WorkflowRun::class);
    }
}
