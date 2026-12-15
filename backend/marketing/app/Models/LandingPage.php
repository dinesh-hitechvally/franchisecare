<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class LandingPage extends Model
{
    use Auditable;
    use BelongsToCompany;
    use SoftDeletes;

    protected $guarded = ['id', 'company_id', 'slug', 'views'];

    public function form()
    {
        return $this->belongsTo(Form::class);
    }

    protected function casts(): array
    {
        return ['design' => 'array', 'published' => 'boolean'];
    }
}
