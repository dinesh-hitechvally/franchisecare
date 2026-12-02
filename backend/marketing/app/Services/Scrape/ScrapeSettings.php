<?php

namespace App\Services\Scrape;

use App\Models\Company;

/**
 * How a company treats the people its scrapers send, kept in the company's settings under `scrape`:
 *   enabled           scraping is switched on (searches, by hand or by schedule, and adding what they find)
 *   tag_ids, list_ids every scraped person gets these tags and joins these lists
 *   update_existing   someone already in People is completed (empty fields only: nothing is ever overwritten)
 *   run_workflows     scraped people may start workflows (off, so a big scrape does not email everyone by surprise)
 *   accept            what every person must have: EMAIL, PHONE or BOTH (App\Enums\ScrapeRequire)
 *   blocked_domains   email domains that are never added (mailinator.com…)
 *   allowed_domains   when not empty, ONLY people with an email on one of these domains are added
 *   blocked_sites     websites that are never searched, even when they are in the list of websites to search
 *   search_keywords   words to look for on the web, one search each ("dentist sydney contact"); used only while no website is listed
 *   search_api_key    the key of the web search service (Brave Search); never shown again once saved
 *   follow_links      while no website is listed, also find websites by following links on the pages read
 *   discovery_per_run how many found websites are searched in one run (1 to 500)
 *   crawl_every       how often the crawler searches the domains by itself: OFF, DAILY, WEEKLY or MONTHLY (App\Enums\ScrapeSchedule)
 *   max_pages         pages read on one website in one search (1 to 30)
 *   skip_role_emails  leave out addresses like info@ and sales@ that belong to a mailbox, not a person
 *   own_domain_only   keep only addresses on the website's own domain
 * Scraped people are never subscribed: they have not agreed to marketing.
 */
class ScrapeSettings
{
    public const DEFAULTS = [
        'enabled' => true,
        'tag_ids' => [],
        'list_ids' => [],
        'update_existing' => true,
        'run_workflows' => false,
        'accept' => 'EMAIL',
        'blocked_domains' => [],
        'allowed_domains' => [],
        'blocked_sites' => [],
        'search_keywords' => [],
        'search_api_key' => '',
        'follow_links' => true,
        'discovery_per_run' => 50,
        'last_discovery_at' => null,
        'crawl_every' => 'OFF',
        'max_pages' => 8,
        'skip_role_emails' => false,
        'own_domain_only' => false,
    ];

    public static function get(Company $company): array
    {
        $saved = (array) $company->setting('scrape', []);

        return array_replace(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
    }

    /** Is this host, or a sub-domain of it, on the list? ("mail.acme.com" matches "acme.com"; "www." does not matter.) */
    public static function listed(string $host, array $list): bool
    {
        $host = preg_replace('/^www\./', '', mb_strtolower(trim($host)));
        foreach ($list as $entry) {
            $entry = preg_replace('/^www\./', '', mb_strtolower(trim((string) $entry)));
            if ($entry !== '' && ($host === $entry || str_ends_with($host, '.'.$entry))) {
                return true;
            }
        }

        return false;
    }

    /** Domains as typed (with a scheme, a path, @, www, capitals…) cleaned to plain host names, without duplicates or blanks. */
    public static function cleanDomains(array $values): array
    {
        return collect($values)->map(function ($v) {
            $v = mb_strtolower(trim((string) $v));
            $v = preg_replace('~^[a-z]+://~', '', ltrim($v, '@'));

            return preg_replace('/^www\./', '', explode('/', explode('?', $v)[0])[0]);
        })->filter()->unique()->values()->all();
    }

    /** What the browser may see: everything but the search key, which is only reported as set or not. */
    public static function present(Company $company): array
    {
        $settings = self::get($company);
        $settings['search_key_set'] = (string) $settings['search_api_key'] !== '';
        unset($settings['search_api_key']);

        return $settings;
    }

    public static function save(Company $company, array $values): array
    {
        $settings = array_replace(self::get($company), array_intersect_key($values, self::DEFAULTS)); // what is not given stays as it was
        $all = $company->settings ?? [];
        $all['scrape'] = $settings;
        $company->forceFill(['settings' => $all])->save();

        return $settings;
    }
}
