<?php

namespace App\Models;

use App\Casts\Upper;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Services\FormFields;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Form extends Model
{
    use Auditable;
    use BelongsToCompany;
    use SoftDeletes;

    protected $guarded = ['id', 'company_id', 'slug', 'views', 'submissions'];

    protected function casts(): array
    {
        return [
            'type' => Upper::class,
            'fields' => 'array', 'style' => 'array', 'list_ids' => 'array', 'tag_ids' => 'array', 'notify_emails' => 'array',
            'active' => 'boolean', 'save_person' => 'boolean', 'subscribe' => 'boolean', 'autoreply' => 'boolean', 'autoreply_attachments' => 'array',
        ];
    }

    /** Fields in the current builder shape (upgrades forms saved before the builder existed). */
    public function builderFields(): array
    {
        return FormFields::normalize($this->fields);
    }

    public function resolvedStyle(): array
    {
        return FormFields::style($this->style);
    }
}
