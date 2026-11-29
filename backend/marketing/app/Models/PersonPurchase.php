<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** One purchase a platform reported for a person (a successful payment). Table: person_purchases. */
class PersonPurchase extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['purchased_at' => 'datetime', 'amount' => 'integer'];
    }

    public function person()
    {
        return $this->belongsTo(Person::class)->withTrashed();
    }
}
