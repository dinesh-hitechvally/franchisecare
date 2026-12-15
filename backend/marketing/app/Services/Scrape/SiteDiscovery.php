<?php

namespace App\Services\Scrape;

use App\Enums\ScrapeStatus;
use App\Models\Company;
use App\Models\ScrapeDomain;

/**
 * Finds websites to search while none is listed: from a web search, and from links on the pages already read. A found website is remembered
 * (so it is searched once, and again on the schedule), unless it is blocked, a platform nobody's contacts live on, or one we already know.
 */
class SiteDiscovery
{
    /** True while the company has listed no website: then the crawler finds its own. A listed website turns the list into a strict allow-list. */
    public static function active(Company $company): bool
    {
        return ! ScrapeDomain::withoutGlobalScope('company')->where('company_id', $company->id)->where('source', 'LISTED')->exists();
    }

    /** Is this a website nobody's contacts live on (a social network, a search engine, a platform)? */
    public static function ignored(string $host): bool
    {
        return ScrapeSettings::listed($host, (array) config('scrape.ignore_hosts'));
    }

    /**
     * Remembers the website behind an address as one to search, and says so in the log. Returns it, or null when it is not taken.
     *
     * @param  string  $via  what led to it: the search words, or the website whose page linked to it
     * @param  string|null  $loggedAs  the website to put in the log line (the one that linked to it); null for a web search
     */
    public static function add(Company $company, string $url, string $via, array $settings, ?string $loggedAs = null, ?string $pageUrl = null): ?ScrapeDomain
    {
        $parts = parse_url(trim($url));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $bare = (string) preg_replace('/^www\./', '', $host);
        if (! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || ! preg_match('/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9\-]+)*\.[a-z]{2,}$/', $bare) // a real name: not an address, not "localhost"
            || self::ignored($bare)
            || ScrapeSettings::listed($bare, $settings['blocked_sites'])) {
            return null;
        }
        $known = ScrapeDomain::withoutGlobalScope('company')->where('company_id', $company->id);
        if ((clone $known)->where('host', $bare)->exists() || (clone $known)->where('source', 'FOUND')->count() >= (int) config('scrape.max_found')) {
            return null;
        }

        $domain = (new ScrapeDomain())->forceFill([
            'company_id' => $company->id, 'url' => mb_substr($parts['scheme'].'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : ''), 0, 500), 'host' => $bare, 'source' => 'FOUND', 'found_via' => mb_substr($via, 0, 255),
        ]);
        $domain->save();
        ScrapeIntake::log($company, ScrapeStatus::Discovered, [
            'domain' => $loggedAs ?? $bare, 'source_url' => $pageUrl ?? $domain->url, 'scraper' => $loggedAs ? Crawler::SCRAPER : 'Web search',
            'message' => $loggedAs ? "Found a new website to search: $bare." : "Found a new website to search: $bare (by searching for “{$via}”).",
        ]);

        return $domain;
    }
}
