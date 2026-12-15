<?php

namespace App\Jobs;

use App\Models\Company;
use App\Models\ScrapeDomain;
use App\Services\Scrape\Crawler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Searches one website for contact details (see App\Services\Scrape\Crawler). One job per website, so a slow site holds up nobody else. */
class CrawlScrapeDomainJob implements ShouldQueue
{
    use Queueable;

    /** A search is not repeated by itself when it fails: the next scheduled run tries again. */
    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $domainId)
    {
    }

    /** Marks a website as waiting for its search, and queues it. */
    public static function start(ScrapeDomain $domain): void
    {
        $domain->forceFill(['run_state' => 'QUEUED'])->save();
        static::dispatch($domain->id);
    }

    public function handle(): void
    {
        $domain = ScrapeDomain::withoutGlobalScope('company')->find($this->domainId);
        $company = $domain ? Company::find($domain->company_id) : null;
        if (! $domain || ! $company || $domain->status !== 'ACTIVE') {
            $domain?->forceFill(['run_state' => 'IDLE'])->save();

            return;
        }

        $domain->forceFill(['run_state' => 'RUNNING'])->save();
        try {
            $stats = (new Crawler($company))->crawl($domain);
            $result = $stats['pages'].' page'.($stats['pages'] === 1 ? '' : 's').' read: '.$stats['added'].' added, '.$stats['updated'].' updated'
                .($stats['unread'] ? ', '.$stats['unread'].' not read' : '').'.';
        } catch (Throwable $e) {
            report($e);
            $result = 'The search stopped because of an error.';
        }
        $domain->forceFill(['run_state' => 'IDLE', 'last_run_at' => now(), 'last_result' => $result])->save();
    }

    /** The job died (a timeout, the worker was stopped): the website must not stay "running" for ever. */
    public function failed(?Throwable $e): void
    {
        ScrapeDomain::withoutGlobalScope('company')->whereKey($this->domainId)->update(['run_state' => 'IDLE', 'last_result' => 'The search was interrupted.']);
    }
}
