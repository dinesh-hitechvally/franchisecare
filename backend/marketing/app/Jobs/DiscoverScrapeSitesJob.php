<?php

namespace App\Jobs;

use App\Enums\ScrapeStatus;
use App\Models\Company;
use App\Models\ScrapeDomain;
use App\Services\Scrape\ScrapeIntake;
use App\Services\Scrape\ScrapeSettings;
use App\Services\Scrape\SiteDiscovery;
use App\Services\Scrape\WebSearch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * A search run for a company with no website listed: it searches the web for the company's words to find websites, then starts the search
 * of the websites found (new ones first), as many as the settings allow per run. Websites found through links are taken up by the next run.
 */
class DiscoverScrapeSitesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $companyId)
    {
    }

    public function handle(): void
    {
        $company = Company::find($this->companyId);
        if (! $company) {
            return;
        }
        $settings = ScrapeSettings::get($company);
        if (! $settings['enabled'] || ! SiteDiscovery::active($company)) { // a listed website means: only those, nothing is found by itself
            return;
        }
        ScrapeSettings::save($company, ['last_discovery_at' => now()->toIso8601String()]);

        $keywords = array_values(array_filter((array) $settings['search_keywords']));
        $key = (string) $settings['search_api_key'];
        $log = fn (ScrapeStatus $status, string $message) => ScrapeIntake::log($company, $status, ['scraper' => 'Web search', 'message' => $message]);

        if ($keywords && $key !== '') {
            $search = new WebSearch($key);
            foreach ($keywords as $words) {
                try {
                    $urls = $search->search($words);
                } catch (RuntimeException $e) {
                    $log(ScrapeStatus::Unreachable, "Web search for “{$words}” failed: ".$e->getMessage());
                    if ($e->getCode() === 401) {
                        break; // a refused key will be refused every time
                    }

                    continue;
                }
                $new = 0;
                foreach ($urls as $url) {
                    $new += SiteDiscovery::add($company, $url, $words, $settings) ? 1 : 0;
                }
                $log(ScrapeStatus::Searched, "Searched the web for “{$words}”: ".count($urls).' result'.(count($urls) === 1 ? '' : 's').", $new new website".($new === 1 ? '' : 's').'.');
            }
        } elseif (! ScrapeDomain::withoutGlobalScope('company')->where('company_id', $company->id)->where('source', 'FOUND')->exists()) {
            $log(ScrapeStatus::Unreachable, 'Nothing to search: no website is listed, and the web search is not set up (it needs words to search for and a search key).');

            return;
        }

        // the websites found, new ones first, up to this run's share
        $next = ScrapeDomain::withoutGlobalScope('company')->where('company_id', $company->id)->where('source', 'FOUND')->where('status', 'ACTIVE')->where('run_state', 'IDLE')
            ->orderByRaw('last_run_at IS NOT NULL')->orderBy('last_run_at')->orderBy('id')->limit(max(1, min(500, (int) $settings['discovery_per_run'])))->get();
        foreach ($next as $domain) {
            CrawlScrapeDomainJob::start($domain);
        }
    }
}
