<?php

namespace App\Services\Scrape;

use App\Enums\ScrapeStatus;
use App\Models\Company;
use App\Models\ScrapeDomain;
use App\Services\UrlGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Searches one website for contact details, politely: it follows the site's robots.txt, waits between requests, identifies itself, never
 * leaves the website, and reads only a few pages that look like contact pages (contact, about, team…). Every page it tries leaves a line in the
 * scraping log, and everyone it finds goes through the same intake as an outside scraper: added not subscribed, or only completed.
 */
class Crawler
{
    public const SCRAPER = 'Crawler';

    /** Words in a link's address or text that suggest a page with people or contact details. */
    protected const KEYWORDS = ['contact', 'about', 'team', 'staff', 'people', 'leadership', 'management', 'directory', 'who-we-are', 'our-people', 'meet', 'faculty', 'experts', 'partners', 'kontakt', 'impressum', 'support', 'office', 'locations', 'enquir'];

    /** Pages to try when the start page links to none of those. */
    protected const GUESSES = ['/contact', '/contact-us', '/about', '/about-us', '/team', '/our-team'];

    /** Mailboxes that belong to a role, not a person. */
    protected const ROLE_MAILBOXES = ['info', 'contact', 'sales', 'support', 'admin', 'hello', 'office', 'enquiries', 'enquiry', 'mail', 'webmaster', 'postmaster', 'noreply', 'no-reply', 'donotreply', 'marketing', 'hr', 'jobs', 'careers', 'billing', 'accounts', 'help', 'service', 'team', 'press', 'media'];

    protected array $settings;

    /** Addresses and numbers already taken in this search, so the same one is not logged on every page. */
    protected array $seen = [];

    /** Does this search find websites through links? Only while no website is listed (a listed website means: only those). */
    protected bool $following = false;

    /** New websites taken from links in this search. */
    protected int $linked = 0;

    public function __construct(protected Company $company)
    {
        $this->settings = ScrapeSettings::get($company);
    }

    /** @return array{pages: int, unread: int, added: int, updated: int, skipped: int, failed: int} */
    public function crawl(ScrapeDomain $domain): array
    {
        $stats = ['pages' => 0, 'unread' => 0, 'added' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $host = $domain->host;
        $log = fn (ScrapeStatus $status, ?string $url, string $message) => ScrapeIntake::log($this->company, $status, ['source_url' => $url, 'scraper' => self::SCRAPER, 'domain' => $host, 'message' => $message]);

        $parts = parse_url($domain->url) ?: [];
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? $host).(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (ScrapeSettings::listed($host, $this->settings['blocked_sites'])) { // a blocked website is never searched, whatever else says
            $log(ScrapeStatus::Blocked, $domain->url, 'Not searched: this website is on the blocked list in Scrap settings.');
            $stats['unread']++;

            return $stats;
        }

        $this->following = (bool) $this->settings['follow_links'] && SiteDiscovery::active($this->company);
        $this->linked = 0;

        $robots = $this->robots($origin, $host, $log, $stats);
        if (! $robots) {
            return $stats;
        }
        $delay = min(5.0, max((float) config('scrape.delay'), $robots->crawlDelay));
        $max = max(1, min(30, (int) $this->settings['max_pages']));

        $queue = [$domain->url];
        $tried = [];
        $first = true;
        while ($queue && ($stats['pages'] + $stats['unread']) < $max) {
            $url = array_shift($queue);
            $key = rtrim(strtolower($url), '/');
            if (isset($tried[$key])) {
                continue;
            }
            $tried[$key] = true;

            $path = (parse_url($url, PHP_URL_PATH) ?: '/').(($q = parse_url($url, PHP_URL_QUERY)) ? '?'.$q : '');
            if (! $robots->allows($path)) {
                $log(ScrapeStatus::Blocked, $url, "Not read: the website's robots.txt does not allow crawlers there.");
                $stats['unread']++;

                continue;
            }
            if (! $first && $delay > 0) {
                usleep((int) ($delay * 1_000_000)); // wait between two requests to the same site
            }

            $page = $this->get($url, $host);
            if (isset($page['error']) || ($page['status'] ?? 0) >= 400 || ! str_contains((string) ($page['type'] ?? ''), 'html')) {
                $log(ScrapeStatus::Unreachable, $url, 'Not read: '.($page['error'] ?? (($page['status'] ?? 0) >= 400 ? 'the site answered HTTP '.$page['status'].'.' : 'it is not a web page ('.($page['type'] ?: 'unknown type').').')));
                $stats['unread']++;
                $first = false;

                continue;
            }

            $stats['pages']++;
            $extracted = PageExtractor::extract($page['body'], $page['url']);
            [$rows, $left] = $this->rows($extracted, $page['url'], $host);
            $found = count(array_unique(array_filter(array_column($rows, 'email')))).' email'.(count(array_unique(array_filter(array_column($rows, 'email')))) === 1 ? '' : 's')
                .', '.count(array_unique(array_filter(array_column($rows, 'phone')))).' phone number'.(count(array_unique(array_filter(array_column($rows, 'phone')))) === 1 ? '' : 's');
            $log(ScrapeStatus::Fetched, $page['url'], 'Read the page: '.($rows ? "found $found" : 'nothing new found').($left ? " ($left left out by the settings)" : '').'.');

            if ($rows) {
                foreach (ScrapeIntake::ingest($this->company, $rows, self::SCRAPER, $host) as $result) {
                    $stats[match ($result['status']) {
                        'ADDED' => 'added', 'UPDATED' => 'updated', 'FAILED' => 'failed', default => 'skipped'
                    }]++;
                }
            }
            $this->follow($extracted['links'], $page['url'], $host);
            if ($first) { // the pages worth reading next are the ones the start page points to
                $queue = array_merge($queue, $this->candidates($extracted['links'], $page['url'], $origin, $host, $max - 1));
            }
            $first = false;
        }

        return $stats;
    }

    /** Links to other websites become websites to search (a few per site), unless they are blocked, a platform, or already known. */
    protected function follow(array $links, string $pageUrl, string $host): void
    {
        if (! $this->following) {
            return;
        }
        foreach ($links as $link) {
            if ($this->linked >= (int) config('scrape.links_per_site')) {
                return;
            }
            $to = (string) parse_url($link['href'], PHP_URL_HOST);
            if ($to === '' || $this->sameSite($to, $host)) {
                continue;
            }
            if (SiteDiscovery::add($this->company, $link['href'], $host, $this->settings, $host, $pageUrl)) {
                $this->linked++;
            }
        }
    }

    /** The site's robots.txt, or null (after logging why) when the search cannot go on. */
    protected function robots(string $origin, string $host, callable $log, array &$stats): ?Robots
    {
        try {
            UrlGuard::assertPublic($origin);
        } catch (InvalidArgumentException $e) {
            $log(ScrapeStatus::Unreachable, $origin, 'Not searched: '.$e->getMessage());
            $stats['unread']++;

            return null;
        }
        $res = $this->get($origin.'/robots.txt', $host);
        $status = $res['status'] ?? 0;
        if (isset($res['error']) || $status >= 500) {
            $log(ScrapeStatus::Unreachable, $origin, 'Not searched: '.($res['error'] ?? "the site answered HTTP $status for robots.txt.").' It will be tried again next time.');
            $stats['unread']++;

            return null;
        }
        if ($status === 401 || $status === 403) {
            $log(ScrapeStatus::Blocked, $origin, 'Not searched: the website does not allow crawlers (it refuses robots.txt).');
            $stats['unread']++;

            return null;
        }

        return $status === 200 ? Robots::parse((string) $res['body'], (string) config('scrape.user_agent')) : Robots::allowAll(); // no robots.txt: everything may be read
    }

    /** One request, following redirects by hand so that none leaves the website or reaches a private address. */
    protected function get(string $url, string $host): array
    {
        for ($hop = 0; $hop <= 3; $hop++) {
            try {
                UrlGuard::assertPublic($url);
            } catch (InvalidArgumentException $e) {
                return ['error' => 'it is not allowed ('.$e->getMessage().').'];
            }
            try {
                $res = Http::withHeaders(['User-Agent' => (string) config('scrape.user_agent'), 'Accept' => 'text/html,application/xhtml+xml'])
                    ->timeout((int) config('scrape.timeout'))->withoutRedirecting()->get($url);
            } catch (ConnectionException) {
                return ['error' => 'the website did not answer.'];
            } catch (Throwable) {
                return ['error' => 'the page could not be fetched.'];
            }
            if ($res->redirect()) {
                $next = $res->header('Location') ? PageExtractor::absolute($res->header('Location'), $url) : '';
                if ($next === '') {
                    return ['error' => 'it redirects nowhere.'];
                }
                if (ScrapeSettings::listed((string) parse_url($next, PHP_URL_HOST), $this->settings['blocked_sites']) || ! $this->sameSite((string) parse_url($next, PHP_URL_HOST), $host)) {
                    return ['error' => 'it redirects to another website ('.parse_url($next, PHP_URL_HOST).'), which is not followed.'];
                }
                $url = $next;

                continue;
            }

            return ['status' => $res->status(), 'type' => strtolower((string) $res->header('Content-Type')), 'body' => substr($res->body(), 0, (int) config('scrape.max_bytes')), 'url' => $url];
        }

        return ['error' => 'it redirects too many times.'];
    }

    protected function sameSite(string $a, string $b): bool
    {
        $strip = fn ($h) => preg_replace('/^www\./', '', strtolower($h));

        return $strip($a) === $strip($b);
    }

    /** The links worth reading next: on this website, and looking like a contact, about or team page. */
    protected function candidates(array $links, string $from, string $origin, string $host, int $limit): array
    {
        $best = [];
        foreach ($links as $i => $link) {
            $href = $link['href'];
            if (! preg_match('~^https?://~i', $href) || ! $this->sameSite((string) parse_url($href, PHP_URL_HOST), $host) || preg_match('/\.(pdf|jpe?g|png|gif|svg|webp|zip|docx?|xlsx?|pptx?|mp[34]|avi|mov|css|js|xml|json)(\?|$)/i', $href)) {
                continue;
            }
            $haystack = strtolower((parse_url($href, PHP_URL_PATH) ?: '').' '.$link['text']);
            $score = count(array_filter(self::KEYWORDS, fn ($k) => str_contains($haystack, $k)));
            $key = rtrim($href, '/');
            if ($score > 0 && $key !== rtrim($from, '/') && (! isset($best[$key]) || $score > $best[$key][0])) {
                $best[$key] = [$score, $i, $href];
            }
        }
        $scored = array_values($best);
        usort($scored, fn ($x, $y) => [$y[0], $x[1]] <=> [$x[0], $y[1]]); // the likeliest first, then in page order
        $urls = array_slice(array_column($scored, 2), 0, max(0, $limit));

        return $urls ?: array_map(fn ($p) => $origin.$p, array_slice(self::GUESSES, 0, max(0, $limit)));
    }

    /**
     * The people on a page, as intake rows. A person with their details together (schema.org) is one row; each other address is a row, with
     * the name from its link when it has one; a lone address and a lone number on a page are taken to belong together.
     *
     * @return array{0: list<array<string, string|null>>, 1: int} the rows, and how many addresses the settings left out
     */
    protected function rows(array $page, string $url, string $host): array
    {
        $left = 0;
        $keepEmail = function (?string $email) use ($host, &$left): ?string {
            if ($email === null) {
                return null;
            }
            $domain = substr(strrchr($email, '@') ?: '', 1);
            $own = $this->sameSite($domain, $host) || str_ends_with($domain, '.'.preg_replace('/^www\./', '', $host)) || str_ends_with(preg_replace('/^www\./', '', $host), '.'.$domain);
            if (($this->settings['own_domain_only'] && ! $own) || ($this->settings['skip_role_emails'] && in_array(strstr($email, '@', true), self::ROLE_MAILBOXES, true))) {
                $left++;

                return null;
            }

            return $email;
        };
        $split = function (?string $name): array {
            $words = $name ? explode(' ', $name, 2) : [];

            return [$words[0] ?? null, $words[1] ?? null];
        };

        $rows = [];
        $usedEmails = $usedPhones = [];
        foreach ($page['people'] as $p) {
            $email = $keepEmail($p['email']);
            if (($email === null && ! $p['phone']) || $this->taken($email, $p['phone'])) {
                continue;
            }
            [$first, $last] = $split($p['name']);
            $rows[] = ['email' => $email, 'phone' => $p['phone'], 'first_name' => $first, 'last_name' => $last, 'source_url' => $url];
            $usedEmails[] = $p['email'];
            $usedPhones[] = $p['phone'];
        }

        $freeEmails = array_values(array_filter(array_diff($page['emails'], $usedEmails), fn ($e) => ! $this->taken($e, null, false)));
        $freePhones = array_values(array_filter(array_diff($page['phones'], $usedPhones), fn ($p) => ! $this->taken(null, $p, false)));
        $emailRows = [];
        foreach ($freeEmails as $email) {
            if ($kept = $keepEmail($email)) {
                [$first, $last] = $split($page['names'][$email] ?? null);
                $emailRows[] = ['email' => $kept, 'phone' => null, 'first_name' => $first, 'last_name' => $last, 'source_url' => $url];
            }
        }
        if (count($emailRows) === 1 && count($freePhones) === 1) { // a contact page with one address and one number: they belong together
            $emailRows[0]['phone'] = $freePhones[0];
            $freePhones = [];
        }
        foreach ($emailRows as $row) {
            $this->taken($row['email'], $row['phone']);
            $rows[] = $row;
        }
        foreach ($freePhones as $phone) {
            $this->taken(null, $phone);
            $rows[] = ['email' => null, 'phone' => $phone, 'first_name' => null, 'last_name' => null, 'source_url' => $url];
        }

        return [$rows, $left];
    }

    /** Has this address or number already been taken in this search? With $mark it is remembered. */
    protected function taken(?string $email, ?string $phone, bool $mark = true): bool
    {
        $keys = array_filter([$email ? 'e:'.$email : null, $phone ? 'p:'.preg_replace('/\D+/', '', $phone) : null]);
        $already = $keys && count(array_intersect($keys, $this->seen)) === count($keys);
        if ($mark) {
            $this->seen = array_values(array_unique(array_merge($this->seen, $keys)));
        }

        return $already;
    }
}
