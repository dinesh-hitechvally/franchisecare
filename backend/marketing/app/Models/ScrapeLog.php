<?php

namespace App\Models;

use App\Enums\ScrapeStatus;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * One person a scraper sent, and what happened to it. Table: scrape_logs.
 *
 * @property ScrapeStatus $status
 */
class ScrapeLog extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['status' => ScrapeStatus::class, 'created_at' => 'datetime'];
    }

    public function person()
    {
        return $this->belongsTo(Person::class)->withTrashed();
    }
}
