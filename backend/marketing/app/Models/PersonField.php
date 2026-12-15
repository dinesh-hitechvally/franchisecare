<?php

namespace App\Models;

use App\Casts\Upper;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A custom data field a company keeps on its people (e.g. "Company name", "Plan"). */
class PersonField extends Model
{
    use Auditable;
    use BelongsToCompany;
    use SoftDeletes;

    public const TYPES = ['text', 'textarea', 'number', 'date', 'dropdown', 'radio', 'checkbox'];

    protected $guarded = ['id', 'company_id', 'key'];

    protected function casts(): array
    {
        return ['type' => Upper::class, 'options' => 'array'];
    }

    public function values()
    {
        return $this->hasMany(PersonFieldValue::class);
    }

    /** Null when $value is acceptable for this field, otherwise a message saying why not. */
    public function problemWith(string $value): ?string
    {
        return match ($this->type) {
            'number' => is_numeric($value) ? null : "{$this->label} must be a number.",
            'date' => strtotime($value) !== false ? null : "{$this->label} must be a date.",
            'dropdown', 'radio' => in_array($value, $this->options ?? [], true) ? null : "{$this->label} must be one of the listed options.",
            'checkbox' => in_array($value, ['Yes', 'No'], true) ? null : "{$this->label} must be Yes or No.",
            default => mb_strlen($value) > 2000 ? "{$this->label} is too long." : null,
        };
    }
}
