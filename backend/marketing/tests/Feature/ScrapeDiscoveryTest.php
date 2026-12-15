<?php

namespace Tests\Feature;

use App\Jobs\CrawlScrapeDomainJob;
use App\Jobs\DiscoverScrapeSitesJob;
use App\Models\Company;
use App\Models\ScrapeDomain;
use App\Models\ScrapeLog;
use App\Services\Scrape\Crawler;
use App\Services\Scrape\ScrapeSettings;
use App\Services\Scrape\SiteDiscovery;
use App\Services\Scrape\WebSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/** With no website listed the crawler finds its own: a web search for the company's words, and links on the pages it reads. */
class ScrapeDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    protected array $h;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.outbound.allow_private' => true, 'scrape.delay' => 0]);
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/register', ['company_name' => 'Acme', 'name' => 'Olive', 'email' => 'o@acme.com', 'password' => 'password123', 'password_confirmation' => 'password123'])->assertOk()->json('token');
        $this->h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $this->company = Company::firstOrFail();
        Queue::fake();
    }

    protected function api(string $method, string $uri, array $data = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, $uri, $data, $this->h);
    }

    protected function settings(array $over): void
    {
        $this->company->refresh();
        ScrapeSettings::save($this->company, $over);
        $this->company->refresh();
    }

    protected function domain(string $host, array $over = []): ScrapeDomain
    {
        $domain = (new ScrapeDomain())->forceFill(['company_id' => $this->company->id, 'url' => 'https://'.$host, 'host' => $host] + $over);
        $domain->save();

        return $domain;
    }

    /** A pretend search service that answers with these result addresses (and records what it was asked). */
    protected function search(array $byWords, int $status = 200): void
    {
        Http::swap(new Factory());
        Http::fake(function (Request $r) use ($byWords, $status) {
            if (! str_contains($r->url(), 'api.search.brave.com')) {
                return Http::response('', 404);
            }
            parse_str(parse_url($r->url(), PHP_URL_QUERY) ?: '', $q);
            $urls = $byWords[$q['q'] ?? ''] ?? [];

            return Http::response(['web' => ['results' => array_map(fn ($u) => ['url' => $u, 'title' => 'x'], $urls)]], $status);
        });
    }

    protected function logs(string $status)
    {
        return ScrapeLog::withoutGlobalScopes()->where('status', $status)->orderBy('id')->get();
    }

    // ------------------------------------------------------------------ the web search

    public function test_the_web_search_sends_the_key_and_the_words_and_returns_the_addresses(): void
    {
        $this->search(['dentist sydney' => ['https://a.test/', 'https://b.test/contact']]);

        $urls = (new WebSearch('the-key'))->search('dentist sydney');

        $this->assertSame(['https://a.test/', 'https://b.test/contact'], $urls);
        Http::assertSent(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return $r->hasHeader('X-Subscription-Token', 'the-key') && $q === ['q' => 'dentist sydney', 'count' => '20'];
        });
    }

    public function test_the_web_search_explains_what_went_wrong(): void
    {
        foreach ([[401, 'refused the key'], [403, 'refused the key'], [429, 'limiting requests'], [500, 'HTTP 500']] as [$status, $text]) {
            $this->search(['x' => []], $status);
            try {
                (new WebSearch('k'))->search('x');
                $this->fail("Expected a failure for $status");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($text, $e->getMessage());
                $this->assertSame(in_array($status, [401, 403], true) ? 401 : 0, $e->getCode());
            }
        }
    }

    // ------------------------------------------------------------------ remembering a found website

    public function test_a_found_website_is_remembered_once_and_logged(): void
    {
        $settings = ScrapeSettings::get($this->company);

        $domain = SiteDiscovery::add($this->company, 'https://www.Acme-Dental.test/about?x=1', 'dentist sydney', $settings);

        $this->assertSame(['acme-dental.test', 'https://www.acme-dental.test', 'FOUND', 'dentist sydney'], [$domain->host, $domain->url, $domain->source, $domain->found_via]);
        $log = $this->logs('DISCOVERED')->sole();
        $this->assertSame(['acme-dental.test', 'Web search'], [$log->domain, $log->scraper]);
        $this->assertStringContainsString('by searching for “dentist sydney”', $log->message);

        $this->assertNull(SiteDiscovery::add($this->company, 'https://acme-dental.test/', 'again', $settings)); // already known, with or without www
        $this->assertSame('http://port-site.test:8080', SiteDiscovery::add($this->company, 'http://port-site.test:8080/team', 'x', $settings)->url); // a port is part of the address
        $this->assertSame(2, ScrapeDomain::withoutGlobalScopes()->count());
    }

    public function test_websites_nobody_has_contacts_on_and_blocked_ones_are_never_taken(): void
    {
        $this->settings(['blocked_sites' => ['evil.test']]);
        $settings = ScrapeSettings::get($this->company);

        foreach (['https://www.facebook.com/acme', 'https://en.wikipedia.org/wiki/X', 'https://m.youtube.com/watch', 'https://shop.evil.test/', 'https://evil.test/',
            'http://127.0.0.1/', 'http://localhost/', 'ftp://files.test/', 'mailto:a@b.test', 'not a url', 'https://singleword/'] as $url) {
            $this->assertNull(SiteDiscovery::add($this->company, $url, 'x', $settings), $url);
        }
        $this->assertNotNull(SiteDiscovery::add($this->company, 'https://facebook.com.fake-site.test/', 'x', $settings)); // only the real host counts
        $this->assertSame(1, ScrapeDomain::withoutGlobalScopes()->count());
    }

    public function test_it_stops_finding_websites_at_the_limit(): void
    {
        config(['scrape.max_found' => 2]);
        $settings = ScrapeSettings::get($this->company);

        $took = collect(['a.test', 'b.test', 'c.test'])->map(fn ($h) => SiteDiscovery::add($this->company, "https://$h", 'x', $settings))->filter()->count();

        $this->assertSame(2, $took);
    }

    public function test_a_listed_website_turns_the_list_into_a_strict_allow_list(): void
    {
        $this->assertTrue(SiteDiscovery::active($this->company)); // nothing listed: anywhere
        $this->domain('found.test', ['source' => 'FOUND']);
        $this->assertTrue(SiteDiscovery::active($this->company)); // a found website is not a listed one

        $this->domain('listed.test');

        $this->assertFalse(SiteDiscovery::active($this->company)); // now only listed websites
    }

    // ------------------------------------------------------------------ a discovery run

    public function test_a_run_searches_the_web_for_each_word_and_starts_the_search_of_what_it_found(): void
    {
        $this->settings(['search_keywords' => ['dentist sydney', 'orthodontist'], 'search_api_key' => 'k', 'discovery_per_run' => 2]);
        $this->search([
            'dentist sydney' => ['https://smile.test/', 'https://www.facebook.com/smile', 'https://teeth.test/contact'],
            'orthodontist' => ['https://smile.test/about', 'https://braces.test/'],
        ]);

        (new DiscoverScrapeSitesJob($this->company->id))->handle();

        $this->assertEqualsCanonicalizing(['smile.test', 'teeth.test', 'braces.test'], ScrapeDomain::withoutGlobalScopes()->pluck('host')->all()); // the social network is not taken
        $searched = $this->logs('SEARCHED');
        $this->assertSame('Searched the web for “dentist sydney”: 3 results, 2 new websites.', $searched[0]->message);
        $this->assertSame('Searched the web for “orthodontist”: 2 results, 1 new website.', $searched[1]->message);
        $this->assertSame(3, $this->logs('DISCOVERED')->count());
        Queue::assertPushed(CrawlScrapeDomainJob::class, 2); // this run's share, as the setting says; the third waits for the next run
        $this->assertSame(2, ScrapeDomain::withoutGlobalScopes()->where('run_state', 'QUEUED')->count());
        $this->assertNotNull(ScrapeSettings::get($this->company->refresh())['last_discovery_at']);
        Http::assertSentCount(2);
    }

    public function test_new_websites_are_searched_before_ones_already_searched(): void
    {
        $this->settings(['search_keywords' => [], 'search_api_key' => '', 'discovery_per_run' => 1]);
        $old = $this->domain('old.test', ['source' => 'FOUND', 'last_run_at' => now()->subDays(3)]);
        $new = $this->domain('new.test', ['source' => 'FOUND']);

        (new DiscoverScrapeSitesJob($this->company->id))->handle();

        Queue::assertPushed(CrawlScrapeDomainJob::class, fn ($job) => $job->domainId === $new->id);
        Queue::assertNotPushed(CrawlScrapeDomainJob::class, fn ($job) => $job->domainId === $old->id);
    }

    public function test_a_refused_key_stops_the_run_with_a_reason_in_the_log(): void
    {
        $this->settings(['search_keywords' => ['one', 'two'], 'search_api_key' => 'bad']);
        $this->search([], 401);

        (new DiscoverScrapeSitesJob($this->company->id))->handle();

        Http::assertSentCount(1); // not asked again for the second words
        $this->assertSame('Web search for “one” failed: the search service refused the key.', $this->logs('UNREACHABLE')->sole()->message);
        Queue::assertNothingPushed();
    }

    public function test_a_busy_search_service_is_logged_and_the_next_words_are_still_tried(): void
    {
        $this->settings(['search_keywords' => ['one', 'two'], 'search_api_key' => 'k']);
        $this->search([], 429);

        (new DiscoverScrapeSitesJob($this->company->id))->handle();

        Http::assertSentCount(2);
        $this->assertSame(2, $this->logs('UNREACHABLE')->count());
    }

    public function test_with_nothing_to_search_with_the_log_says_so(): void
    {
        (new DiscoverScrapeSitesJob($this->company->id))->handle();

        $this->assertStringContainsString('Nothing to search', $this->logs('UNREACHABLE')->sole()->message);
        Queue::assertNothingPushed();
    }

    public function test_a_run_does_nothing_when_a_website_is_listed_or_scraping_is_off(): void
    {
        $this->settings(['search_keywords' => ['x'], 'search_api_key' => 'k']);
        $this->search(['x' => ['https://a.test/']]);

        $this->domain('listed.test');
        (new DiscoverScrapeSitesJob($this->company->id))->handle();
        $this->assertSame(0, ScrapeDomain::withoutGlobalScopes()->where('source', 'FOUND')->count()); // only the listed ones are searched

        ScrapeDomain::withoutGlobalScopes()->delete();
        $this->settings(['enabled' => false]);
        (new DiscoverScrapeSitesJob($this->company->id))->handle();

        $this->assertSame(0, ScrapeDomain::withoutGlobalScopes()->count());
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ following links

    protected function pageWithLinks(): void
    {
        Http::swap(new Factory());
        Http::fake(function (Request $r) {
            $path = parse_url($r->url(), PHP_URL_PATH) ?: '/';
            if ($path === '/robots.txt') {
                return Http::response('', 404);
            }

            return Http::response('<html><body><p>hello@source-site.test</p>
                <a href="https://partner-one.test/">Partner</a> <a href="https://www.partner-two.test/team">Another</a> <a href="https://facebook.com/source">Facebook</a>
                <a href="https://blocked-partner.test/">Blocked</a> <a href="https://source-site.test/about">Own site</a> <a href="https://p3.test">Three</a>
                <a href="https://p4.test">Four</a> <a href="https://p5.test">Five</a> <a href="https://p6.test">Six</a> <a href="https://partner-one.test/again">Again</a></body></html>', 200, ['Content-Type' => 'text/html']);
        });
    }

    public function test_while_no_website_is_listed_links_to_other_websites_are_found(): void
    {
        $this->pageWithLinks();
        $this->settings(['blocked_sites' => ['blocked-partner.test']]);
        $source = $this->domain('source-site.test', ['source' => 'FOUND']);

        (new Crawler($this->company))->crawl($source);

        $found = ScrapeDomain::withoutGlobalScopes()->where('host', '!=', 'source-site.test')->orderBy('id')->get();
        $this->assertSame(['partner-one.test', 'partner-two.test', 'p3.test', 'p4.test', 'p5.test'], $found->pluck('host')->all()); // five per site, no social network, no blocked site, not itself
        $this->assertSame(['FOUND'], $found->pluck('source')->unique()->all());
        $this->assertSame(['source-site.test'], $found->pluck('found_via')->unique()->all());
        $discovered = $this->logs('DISCOVERED');
        $this->assertSame(5, $discovered->count());
        $this->assertSame(['source-site.test'], $discovered->pluck('domain')->unique()->all()); // logged under the website whose page linked to them
        $this->assertSame('Crawler', $discovered->first()->scraper);
    }

    public function test_links_are_not_followed_when_websites_are_listed_or_the_setting_is_off(): void
    {
        $this->pageWithLinks();
        $source = $this->domain('source-site.test'); // LISTED: a strict allow-list

        (new Crawler($this->company))->crawl($source);

        $this->assertSame(1, ScrapeDomain::withoutGlobalScopes()->count());
        $this->assertSame(0, $this->logs('DISCOVERED')->count());

        ScrapeDomain::withoutGlobalScopes()->delete();
        $this->settings(['follow_links' => false]);
        $found = $this->domain('source-site.test', ['source' => 'FOUND']);

        (new Crawler($this->company))->crawl($found);

        $this->assertSame(1, ScrapeDomain::withoutGlobalScopes()->count());
    }

    // ------------------------------------------------------------------ the screens' endpoints

    public function test_search_now_with_no_website_listed_runs_a_discovery_and_with_some_listed_searches_those(): void
    {
        $this->api('POST', '/api/scrape/crawl')->assertOk()->assertJsonPath('mode', 'DISCOVERY')->assertJsonPath('queued', 0);
        Queue::assertPushed(DiscoverScrapeSitesJob::class, fn ($job) => $job->companyId === $this->company->id);

        $this->domain('listed.test');
        $this->api('POST', '/api/scrape/crawl')->assertOk()->assertJsonPath('mode', 'LISTED')->assertJsonPath('queued', 1);
        Queue::assertPushed(CrawlScrapeDomainJob::class, 1);
    }

    public function test_the_two_lists_are_kept_apart(): void
    {
        $this->domain('listed.test');
        $this->domain('found-a.test', ['source' => 'FOUND', 'found_via' => 'dentist']);
        $this->domain('found-b.test', ['source' => 'FOUND']);

        $this->api('GET', '/api/scrape/domains')->assertOk()->assertJsonCount(1)->assertJsonPath('0.host', 'listed.test');
        $found = $this->api('GET', '/api/scrape/found')->assertOk();
        $this->assertSame(2, $found->json('total'));
        $this->assertSame('found-b.test', $found->json('data.0.host')); // newest first
        $this->assertSame(1, $this->api('GET', '/api/scrape/found?search=found-a')->json('total'));
        $this->assertSame('dentist', $this->api('GET', '/api/scrape/found?search=found-a')->json('data.0.found_via'));
    }

    public function test_a_found_website_can_be_blocked_for_good(): void
    {
        $d = $this->domain('annoying.test', ['source' => 'FOUND']);

        $this->api('POST', "/api/scrape/domains/{$d->id}/block")->assertNoContent();

        $this->assertSame(0, ScrapeDomain::withoutGlobalScopes()->count());
        $this->assertSame(['annoying.test'], ScrapeSettings::get($this->company->refresh())['blocked_sites']);
        $this->assertNull(SiteDiscovery::add($this->company, 'https://www.annoying.test/', 'x', ScrapeSettings::get($this->company))); // never found again
    }

    public function test_listing_a_website_the_crawler_had_found_keeps_it_as_a_listed_one(): void
    {
        $this->domain('smile.test', ['source' => 'FOUND', 'found_via' => 'dentist']);

        $r = $this->api('POST', '/api/scrape/domains', ['urls' => 'https://smile.test/team'])->assertCreated();

        $this->assertSame(1, $r->json('added'));
        $d = ScrapeDomain::withoutGlobalScopes()->sole();
        $this->assertSame(['LISTED', null, 'https://smile.test/team'], [$d->source, $d->found_via, $d->url]);
        $this->assertFalse(SiteDiscovery::active($this->company)); // listing one makes the list a strict allow-list
    }

    // ------------------------------------------------------------------ the settings

    protected function body(array $over = []): array
    {
        return $over + [
            'enabled' => true, 'tag_ids' => [], 'list_ids' => [], 'update_existing' => true, 'run_workflows' => false, 'accept' => 'EMAIL',
            'blocked_domains' => [], 'allowed_domains' => [], 'blocked_sites' => [], 'crawl_every' => 'OFF', 'max_pages' => 8, 'skip_role_emails' => false, 'own_domain_only' => false,
            'search_keywords' => [], 'follow_links' => true, 'discovery_per_run' => 50,
        ];
    }

    public function test_the_search_key_is_write_only(): void
    {
        $r = $this->api('PUT', '/api/scrape/settings', $this->body(['search_api_key' => 'secret-key-123', 'search_keywords' => [' dentist sydney ', '', 'dentist sydney', 'plumber']]))->assertOk();

        $this->assertTrue($r->json('search_key_set'));
        $this->assertArrayNotHasKey('search_api_key', $r->json());
        $this->assertSame(['dentist sydney', 'plumber'], $r->json('search_keywords'));
        $this->assertStringNotContainsString('secret-key-123', $this->api('GET', '/api/scrape/settings')->getContent());
        $this->assertSame('secret-key-123', ScrapeSettings::get($this->company->refresh())['search_api_key']);

        // saving again without the key keeps it; a new one replaces it; only a request removes it
        $this->api('PUT', '/api/scrape/settings', $this->body(['follow_links' => false]))->assertOk()->assertJsonPath('search_key_set', true);
        $this->assertSame('secret-key-123', ScrapeSettings::get($this->company->refresh())['search_api_key']);
        $this->api('PUT', '/api/scrape/settings', $this->body(['search_api_key' => 'other']))->assertOk();
        $this->assertSame('other', ScrapeSettings::get($this->company->refresh())['search_api_key']);
        $this->api('PUT', '/api/scrape/settings', $this->body(['remove_search_key' => true]))->assertOk()->assertJsonPath('search_key_set', false);
        $this->assertSame('', ScrapeSettings::get($this->company->refresh())['search_api_key']);
    }

    public function test_the_new_settings_are_checked(): void
    {
        $this->api('PUT', '/api/scrape/settings', $this->body(['discovery_per_run' => 0]))->assertStatus(422)->assertJsonValidationErrors('discovery_per_run');
        $this->api('PUT', '/api/scrape/settings', $this->body(['discovery_per_run' => 501]))->assertStatus(422);
        $this->api('PUT', '/api/scrape/settings', $this->body(['search_keywords' => array_fill(0, 21, 'x')]))->assertStatus(422)->assertJsonValidationErrors('search_keywords');
        $this->api('PUT', '/api/scrape/settings', $this->body(['follow_links' => 'maybe']))->assertStatus(422);
        $this->api('PUT', '/api/scrape/settings', $this->body(['discovery_per_run' => 500, 'follow_links' => false]))->assertOk()->assertJsonPath('discovery_per_run', 500)->assertJsonPath('follow_links', false);
    }

    // ------------------------------------------------------------------ the schedule

    public function test_by_itself_a_discovery_run_starts_when_it_is_due(): void
    {
        $this->settings(['crawl_every' => 'DAILY']);

        $this->artisan('scrape:crawl')->assertSuccessful();
        Queue::assertPushed(DiscoverScrapeSitesJob::class, 1); // never run: due

        $this->settings(['last_discovery_at' => now()->subHours(3)->toIso8601String()]);
        $this->artisan('scrape:crawl')->assertSuccessful();
        Queue::assertPushed(DiscoverScrapeSitesJob::class, 1); // ran 3 hours ago: not due yet

        $this->settings(['last_discovery_at' => now()->subHours(25)->toIso8601String()]);
        $this->artisan('scrape:crawl')->assertSuccessful();
        Queue::assertPushed(DiscoverScrapeSitesJob::class, 2);
    }

    public function test_with_websites_listed_the_schedule_searches_those_and_does_not_discover(): void
    {
        $this->settings(['crawl_every' => 'DAILY']);
        $this->domain('listed.test');
        $this->domain('found.test', ['source' => 'FOUND']);

        $this->artisan('scrape:crawl')->assertSuccessful();

        Queue::assertNotPushed(DiscoverScrapeSitesJob::class);
        Queue::assertPushed(CrawlScrapeDomainJob::class, 1);
        Queue::assertPushed(CrawlScrapeDomainJob::class, fn ($j) => ScrapeDomain::withoutGlobalScopes()->find($j->domainId)->host === 'listed.test'); // a found website waits
    }
}
