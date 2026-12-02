<?php

namespace App\Console\Commands;

use App\Enums\ScrapeSchedule;
use App\Jobs\CrawlScrapeDomainJob;
use App\Jobs\DiscoverScrapeSitesJob;
use App\Models\Company;
use App\Models\ScrapeDomain;
use App\Services\Scrape\ScrapeSettings;
use App\Services\Scrape\SiteDiscovery;
use Carbon\Carbon;
use Illuminate\Console\Command;

/** Starts the searches that are due: websites whose company chose to search by itself (Scrap settings), and whose turn has come. */
class ScrapeCrawl extends Command
{
    protected $signature = 'scrape:crawl';

    protected $description = 'Search the listed websites for contact details, for companies that chose to do it automatically';

    public function handle(): int
    {
        // a search that was queued or running long ago died with its worker: let it be searched again
        ScrapeDomain::withoutGlobalScope('company')->whereIn('run_state', ['QUEUED', 'RUNNING'])->where('updated_at', '<', now()->subHours(3))->update(['run_state' => 'IDLE']);

        $started = 0;
        // every company is looked at, not only those with websites: one with none listed finds its own (settings are encrypted, so they cannot be filtered in SQL)
        foreach (Company::query()->cursor() as $company) {
            $settings = ScrapeSettings::get($company);
            $days = (ScrapeSchedule::tryFrom((string) $settings['crawl_every']) ?? ScrapeSchedule::Off)->days();
            if (! $settings['enabled'] || $days === 0) {
                continue;
            }
            if (SiteDiscovery::active($company)) { // no website listed: a discovery run finds websites and starts the search of those found
                $last = $settings['last_discovery_at'] ? Carbon::parse($settings['last_discovery_at']) : null;
                if (! $last || $last->lte(now()->subDays($days)->addMinutes(10))) {
                    DiscoverScrapeSitesJob::dispatch($company->id);
                    $started++;
                }

                continue;
            }
            $due = ScrapeDomain::withoutGlobalScope('company')->where('company_id', $company->id)->where('source', 'LISTED')->where('status', 'ACTIVE')->where('run_state', 'IDLE')
                ->where(fn ($q) => $q->whereNull('last_run_at')->orWhere('last_run_at', '<=', now()->subDays($days)->addMinutes(10)))->get();
            foreach ($due as $domain) {
                CrawlScrapeDomainJob::start($domain);
                $started++;
            }
        }
        $this->info("Started $started search".($started === 1 ? '' : 'es').'.');

        return self::SUCCESS;
    }
}
