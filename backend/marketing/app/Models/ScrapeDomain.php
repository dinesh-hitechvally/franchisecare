<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** A website the crawler searches for contact details. Table: scrape_domains. */
class ScrapeDomain extends Model
{
    use BelongsToCompany;

    public const STATUSES = ['ACTIVE', 'PAUSED'];

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['last_run_at' => 'datetime'];
    }
}
