<?php

namespace Tests\Feature;

use App\Jobs\CrawlScrapeDomainJob;
use App\Models\Company;
use App\Models\Person;
use App\Models\ScrapeDomain;
use App\Models\ScrapeLog;
use App\Services\Scrape\Crawler;
use App\Services\Scrape\ScrapeSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** The list of websites to search: adding them, blocking some, searching now and on a schedule. */
class ScrapeDomainsTest extends TestCase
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

    protected function api(string $method, string $uri, array $data = [], ?array $headers = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, $uri, $data, $headers ?? $this->h);
    }

    protected function settings(array $over): void
    {
        $this->company->refresh();
        ScrapeSettings::save($this->company, $over + ScrapeSettings::get($this->company));
    }

    protected function domain(string $host, array $over = []): ScrapeDomain
    {
        $domain = (new ScrapeDomain())->forceFill(['company_id' => $this->company->id, 'url' => 'https://'.$host, 'host' => $host] + $over);
        $domain->save();

        return $domain;
    }

    // ------------------------------------------------------------------ the list

    public function test_websites_are_added_cleaned_and_checked(): void
    {
        $r = $this->api('POST', '/api/scrape/domains', ['urls' => "acme-site.test\nhttps://www.Other-Site.test/team/\nacme-site.test, www.acme-site.test\nnot a site\n@@@\nhttp://third.test:8080/about"])->assertCreated();

        $this->assertSame(3, $r->json('added'));
        $this->assertEqualsCanonicalizing(['acme-site.test', 'other-site.test', 'third.test'], ScrapeDomain::pluck('host')->all());
        $this->assertSame('https://www.other-site.test/team', ScrapeDomain::where('host', 'other-site.test')->value('url')); // where the search starts
        $this->assertSame('http://third.test:8080/about', ScrapeDomain::where('host', 'third.test')->value('url'));
        $reasons = collect($r->json('skipped'))->pluck('reason', 'input');
        $this->assertSame('Already in the list.', $reasons['acme-site.test']);
        $this->assertSame('Already in the list.', $reasons['www.acme-site.test']);
        $this->assertSame('That is not a website address.', $reasons['not a site']);
        $this->assertCount(3, $r->json('domains'));

        $this->api('GET', '/api/scrape/domains')->assertOk()->assertJsonCount(3)->assertJsonPath('0.run_state', 'IDLE')->assertJsonPath('0.status', 'ACTIVE');
    }

    public function test_private_and_blocked_websites_and_too_many_are_refused(): void
    {
        config(['services.outbound.allow_private' => false]);
        $this->settings(['blocked_sites' => ['evil.test']]);

        $r = $this->api('POST', '/api/scrape/domains', ['urls' => ['127.0.0.1', 'localhost', 'www.evil.test', 'shop.evil.test']])->assertCreated();

        $this->assertSame(0, $r->json('added'));
        $reasons = collect($r->json('skipped'))->pluck('reason', 'input');
        $this->assertStringContainsString('not a website address', $reasons['localhost']);   // no dot, not a real website name
        $this->assertStringContainsString('Private or local', $reasons['127.0.0.1']);
        $this->assertSame('This website is on the blocked list in Scrap settings.', $reasons['www.evil.test']);
        $this->assertSame('This website is on the blocked list in Scrap settings.', $reasons['shop.evil.test']); // a sub-domain of a blocked site

        config(['services.outbound.allow_private' => true, 'scrape.max_domains' => 2]);
        $r = $this->api('POST', '/api/scrape/domains', ['urls' => 'a.test
b.test
c.test'])->assertCreated();
        $this->assertSame(2, $r->json('added'));
        $this->assertStringContainsString('list is full', $r->json('skipped.0.reason'));

        $this->api('POST', '/api/scrape/domains', ['urls' => array_map(fn ($i) => "s$i.test", range(1, 101))])->assertStatus(422);
        $this->api('POST', '/api/scrape/domains', [])->assertStatus(422);
    }

    public function test_a_website_can_be_paused_resumed_and_removed(): void
    {
        $d = $this->domain('acme-site.test');

        $this->api('PUT', "/api/scrape/domains/{$d->id}", ['status' => 'PAUSED'])->assertOk()->assertJsonPath('status', 'PAUSED');
        $this->api('PUT', "/api/scrape/domains/{$d->id}", ['status' => 'ACTIVE'])->assertOk()->assertJsonPath('status', 'ACTIVE');
        $this->api('PUT', "/api/scrape/domains/{$d->id}", ['status' => 'GONE'])->assertStatus(422);
        $this->api('DELETE', "/api/scrape/domains/{$d->id}")->assertNoContent();
        $this->assertSame(0, ScrapeDomain::count());
        $this->api('DELETE', '/api/scrape/domains/999')->assertNotFound();
    }

    public function test_the_list_is_per_company_and_only_admins_change_it(): void
    {
        $d = $this->domain('acme-site.test');
        $this->api('POST', '/api/users', ['name' => 'Ed', 'email' => 'ed@acme.com', 'password' => 'password123', 'role' => 'EDITOR'])->assertCreated();
        $this->app['auth']->forgetGuards();
        $edToken = $this->postJson('/api/login', ['email' => 'ed@acme.com', 'password' => 'password123'])->json('token');
        $ed = ['Authorization' => 'Bearer '.$edToken, 'Accept' => 'application/json'];

        $this->api('GET', '/api/scrape/domains', [], $ed)->assertOk()->assertJsonCount(1); // an editor can see it
        $this->api('POST', '/api/scrape/domains', ['urls' => 'x.test'], $ed)->assertForbidden();
        $this->api('PUT', "/api/scrape/domains/{$d->id}", ['status' => 'PAUSED'], $ed)->assertForbidden();
        $this->api('DELETE', "/api/scrape/domains/{$d->id}", [], $ed)->assertForbidden();
        $this->api('POST', "/api/scrape/domains/{$d->id}/crawl", [], $ed)->assertForbidden();
        $this->api('POST', '/api/scrape/crawl', [], $ed)->assertForbidden();

        $other = $this->postJson('/api/register', ['company_name' => 'Other', 'name' => 'Pat', 'email' => 'p@other.com', 'password' => 'password123', 'password_confirmation' => 'password123'])->json('token');
        $o = ['Authorization' => 'Bearer '.$other, 'Accept' => 'application/json'];
        $this->api('GET', '/api/scrape/domains', [], $o)->assertOk()->assertJsonCount(0);
        $this->api('DELETE', "/api/scrape/domains/{$d->id}", [], $o)->assertNotFound(); // not theirs
    }

    // ------------------------------------------------------------------ searching now

    public function test_search_now_queues_the_website_and_refuses_what_makes_no_sense(): void
    {
        $d = $this->domain('acme-site.test');

        $this->api('POST', "/api/scrape/domains/{$d->id}/crawl")->assertOk()->assertJsonPath('run_state', 'QUEUED');
        Queue::assertPushed(CrawlScrapeDomainJob::class, fn ($job) => $job->domainId === $d->id);

        $this->api('POST', "/api/scrape/domains/{$d->id}/crawl")->assertStatus(422); // already waiting
        $paused = $this->domain('paused.test', ['status' => 'PAUSED']);
        $this->api('POST', "/api/scrape/domains/{$paused->id}/crawl")->assertStatus(422);

        $idle = $this->domain('idle.test');
        $this->settings(['enabled' => false]);
        $this->api('POST', "/api/scrape/domains/{$idle->id}/crawl")->assertStatus(422)->assertJsonFragment(['message' => 'Scraping is switched off in Scrap settings, so a search would add nobody.']);
    }

    public function test_search_all_queues_every_active_idle_website(): void
    {
        $this->domain('a.test');
        $this->domain('b.test');
        $this->domain('paused.test', ['status' => 'PAUSED']);
        $this->domain('busy.test', ['run_state' => 'RUNNING']);

        $this->api('POST', '/api/scrape/crawl')->assertOk()->assertJsonPath('queued', 2);

        Queue::assertPushed(CrawlScrapeDomainJob::class, 2);
        $this->assertSame(['QUEUED', 'QUEUED'], ScrapeDomain::whereIn('host', ['a.test', 'b.test'])->orderBy('host')->pluck('run_state')->all());
    }

    // ------------------------------------------------------------------ the job

    protected function pretendSite(): void
    {
        Http::swap(new Factory());
        Http::fake(fn ($r) => parse_url($r->url(), PHP_URL_PATH) !== '/' && parse_url($r->url(), PHP_URL_PATH) !== null ? Http::response('missing', 404) : Http::response('<html><body><p>Write to hello@acme-site.test</p></body></html>', 200, ['Content-Type' => 'text/html']));
    }

    public function test_the_job_searches_and_records_what_happened(): void
    {
        $this->pretendSite();
        $d = $this->domain('acme-site.test', ['run_state' => 'QUEUED']);

        (new CrawlScrapeDomainJob($d->id))->handle();

        $d->refresh();
        $this->assertSame(['IDLE', '1 page read: 1 added, 0 updated, 6 not read.'], [$d->run_state, $d->last_result]); // the common contact pages do not exist
        $this->assertNotNull($d->last_run_at);
        $this->assertSame('hello@acme-site.test', Person::withoutGlobalScopes()->sole()->email);
        $this->assertSame(1, ScrapeLog::withoutGlobalScopes()->where('status', 'FETCHED')->count());
    }

    public function test_the_job_leaves_a_paused_or_vanished_website_alone(): void
    {
        $this->pretendSite();
        $paused = $this->domain('paused.test', ['status' => 'PAUSED', 'run_state' => 'QUEUED']);

        (new CrawlScrapeDomainJob($paused->id))->handle();
        (new CrawlScrapeDomainJob(99999))->handle();

        $this->assertSame('IDLE', $paused->refresh()->run_state);
        $this->assertNull($paused->last_run_at);
        $this->assertSame(0, Person::withoutGlobalScopes()->count());
        Http::assertNothingSent();
    }

    public function test_a_job_that_dies_does_not_leave_the_website_running_for_ever(): void
    {
        $d = $this->domain('acme-site.test', ['run_state' => 'RUNNING']);

        (new CrawlScrapeDomainJob($d->id))->failed(new \RuntimeException('timeout'));

        $this->assertSame(['IDLE', 'The search was interrupted.'], [$d->refresh()->run_state, $d->last_result]);
    }

    // ------------------------------------------------------------------ blocked websites

    public function test_a_blocked_website_is_never_searched_even_when_it_is_in_the_list(): void
    {
        $this->pretendSite();
        $this->settings(['blocked_sites' => ['acme-site.test']]);
        $d = $this->domain('www.acme-site.test');

        $stats = (new Crawler($this->company->refresh()))->crawl($d);

        $this->assertSame([0, 1], [$stats['pages'], $stats['unread']]);
        $this->assertStringContainsString('blocked list', ScrapeLog::withoutGlobalScopes()->where('status', 'BLOCKED')->sole()->message);
        $this->assertSame('www.acme-site.test', ScrapeLog::withoutGlobalScopes()->sole()->domain);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ the schedule

    protected function crawlCommand(): void
    {
        $this->artisan('scrape:crawl')->assertSuccessful();
    }

    public function test_searching_by_itself_starts_only_what_is_due(): void
    {
        $due = $this->domain('due.test', ['last_run_at' => now()->subDays(8)]);
        $new = $this->domain('new.test');
        $recent = $this->domain('recent.test', ['last_run_at' => now()->subDays(2)]);
        $paused = $this->domain('paused.test', ['status' => 'PAUSED']);
        $busy = $this->domain('busy.test', ['run_state' => 'RUNNING']);

        $this->settings(['crawl_every' => 'OFF']);
        $this->crawlCommand();
        Queue::assertNothingPushed(); // the default: only when somebody presses "Search now"

        $this->settings(['crawl_every' => 'WEEKLY']);
        $this->crawlCommand();
        Queue::assertPushed(CrawlScrapeDomainJob::class, 2);
        Queue::assertPushed(CrawlScrapeDomainJob::class, fn ($j) => $j->domainId === $due->id);
        Queue::assertPushed(CrawlScrapeDomainJob::class, fn ($j) => $j->domainId === $new->id);
        $this->assertSame('QUEUED', $due->refresh()->run_state);
        $this->assertSame('IDLE', $recent->refresh()->run_state);
        $this->assertSame('IDLE', $paused->refresh()->run_state);

        $this->crawlCommand(); // run again straight away: nothing is started twice
        Queue::assertPushed(CrawlScrapeDomainJob::class, 2);
    }

    public function test_a_daily_schedule_and_a_switched_off_company_behave(): void
    {
        $this->domain('a.test', ['last_run_at' => now()->subHours(25)]);
        $this->domain('b.test', ['last_run_at' => now()->subHours(5)]);

        $this->settings(['crawl_every' => 'DAILY', 'enabled' => false]);
        $this->crawlCommand();
        Queue::assertNothingPushed(); // scraping is switched off

        $this->settings(['enabled' => true]);
        $this->crawlCommand();
        Queue::assertPushed(CrawlScrapeDomainJob::class, 1);
    }

    public function test_a_search_that_got_stuck_long_ago_is_released(): void
    {
        $stuck = $this->domain('stuck.test', ['run_state' => 'RUNNING']);
        ScrapeDomain::withoutGlobalScopes()->whereKey($stuck->id)->update(['updated_at' => now()->subHours(5)]);
        $fresh = $this->domain('fresh.test', ['run_state' => 'RUNNING']);

        $this->crawlCommand();

        $this->assertSame('IDLE', $stuck->refresh()->run_state);
        $this->assertSame('RUNNING', $fresh->refresh()->run_state);
    }
}
