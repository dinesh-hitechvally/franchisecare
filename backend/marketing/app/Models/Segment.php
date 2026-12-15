<?php

namespace App\Models;

use App\Casts\Upper;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Segment extends Model
{
    use Auditable;
    use BelongsToCompany;
    use SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['match' => Upper::class, 'rules' => 'array'];
    }
}
