<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PeopleList extends Model
{
    use Auditable;
    use BelongsToCompany;
    use SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    public function people()
    {
        return $this->belongsToMany(Person::class, 'people_list_members')->using(PeopleListMember::class);
    }
}
