<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Person;
use App\Models\ScrapeDomain;
use App\Models\ScrapeLog;
use App\Services\Scrape\Crawler;
use App\Services\Scrape\PageExtractor;
use App\Services\Scrape\Robots;
use App\Services\Scrape\ScrapeSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The crawler reads a few contact-like pages of a website, politely, and everything it does is written to the scraping log. */
class ScrapeCrawlerTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.outbound.allow_private' => true, 'scrape.delay' => 0]); // no real addresses are looked up, and no waiting in tests
        $this->postJson('/api/register', ['company_name' => 'Acme', 'name' => 'Olive', 'email' => 'o@acme.com', 'password' => 'password123', 'password_confirmation' => 'password123'])->assertOk();
        $this->company = Company::firstOrFail();
        $this->app['auth']->forgetGuards();
    }

    /** A pretend website: path => html, or ['status' =>, 'body' =>, 'type' =>, 'headers' =>]. Anything else is a 404. */
    protected function site(array $routes): void
    {
        Http::swap(new Factory());
        Http::fake(function (Request $r) use ($routes) {
            $path = parse_url($r->url(), PHP_URL_PATH) ?: '/';
            $route = $routes[$path] ?? ['status' => 404, 'body' => 'Not found'];
            $route = is_string($route) ? ['body' => $route] : $route;

            return Http::response($route['body'] ?? '', $route['status'] ?? 200, ['Content-Type' => $route['type'] ?? 'text/html; charset=utf-8'] + ($route['headers'] ?? []));
        });
    }

    protected function domain(string $host = 'acme-site.test', string $path = ''): ScrapeDomain
    {
        $domain = (new ScrapeDomain())->forceFill(['company_id' => $this->company->id, 'url' => 'https://'.$host.$path, 'host' => $host]);
        $domain->save();

        return $domain;
    }

    protected function crawl(ScrapeDomain $domain): array
    {
        return (new Crawler($this->company))->crawl($domain);
    }

    protected function settings(array $over): void
    {
        ScrapeSettings::save($this->company, $over + ScrapeSettings::get($this->company));
    }

    protected function logs(string $status)
    {
        return ScrapeLog::withoutGlobalScopes()->where('status', $status)->orderBy('id')->get();
    }

    // ------------------------------------------------------------------ robots.txt

    public function test_robots_rules_follow_the_most_specific_match(): void
    {
        $robots = Robots::parse("User-agent: *\nDisallow: /private\nAllow: /private/public\nDisallow: /*.pdf\$\nDisallow: /tmp?\n# a comment\nCrawl-delay: 2\n", 'MarketingContactBot/1.0');

        $this->assertTrue($robots->allows('/'));
        $this->assertTrue($robots->allows('/contact'));
        $this->assertFalse($robots->allows('/private/page'));
        $this->assertTrue($robots->allows('/private/public/page')); // the longer Allow beats the shorter Disallow
        $this->assertFalse($robots->allows('/files/brochure.pdf'));
        $this->assertTrue($robots->allows('/files/brochure.pdf.html'));  // $ means "ends here"
        $this->assertFalse($robots->allows('/tmp?x=1'));
        $this->assertSame(2.0, $robots->crawlDelay);
    }

    public function test_a_group_that_names_the_crawler_wins_over_everybody_and_an_empty_disallow_allows_all(): void
    {
        $body = "User-agent: *\nDisallow: /\n\nUser-agent: MarketingContactBot\nDisallow: /secret\n";
        $robots = Robots::parse($body, 'MarketingContactBot/1.0');
        $this->assertTrue($robots->allows('/contact'));
        $this->assertFalse($robots->allows('/secret/x'));

        $this->assertFalse(Robots::parse($body, 'SomeoneElse/2.0')->allows('/contact'));
        $this->assertTrue(Robots::parse("User-agent: *\nDisallow:\n", 'MarketingContactBot/1.0')->allows('/anything'));
        $this->assertTrue(Robots::allowAll()->allows('/x'));
        $this->assertFalse(Robots::denyAll()->allows('/x'));
    }

    // ------------------------------------------------------------------ one page

    public function test_the_extractor_finds_addresses_numbers_and_names_and_ignores_noise(): void
    {
        $html = <<<'HTML'
<html><body>
  <a href="mailto:jane@acme-site.test?subject=Hi">Jane Doe</a>
  <a href="mailto:info@acme-site.test">info@acme-site.test</a>
  <a href="tel:+61 2 9999 1234">Call</a>
  <p>Sales: sam [at] acme-site [dot] test. Phone: (02) 9888 7777. Order 20241129 today, build 192.168.0.1</p>
  <img src="logo@2x.png" alt="logo@2x.png"> <span>you@example.com</span> <span>bug@sentry.io.png</span>
  <a href="/contact">Contact</a> <a href="team.html">Team</a> <a href="#top">Top</a> <a href="javascript:void(0)">x</a>
  <script>var e = "hidden@acme-site.test";</script>
  <script type="application/ld+json">{"@type":"Person","name":"Bob Smith","email":"mailto:bob@acme-site.test","telephone":"+61 400 111 222"}</script>
</body></html>
HTML;
        $x = PageExtractor::extract($html, 'https://acme-site.test/about/');

        $this->assertEqualsCanonicalizing(['jane@acme-site.test', 'info@acme-site.test', 'sam@acme-site.test'], array_diff($x['emails'], ['bob@acme-site.test']));
        $this->assertNotContains('hidden@acme-site.test', $x['emails']); // scripts are not text
        $this->assertNotContains('you@example.com', $x['emails']);       // a placeholder
        $this->assertSame('Jane Doe', $x['names']['jane@acme-site.test']);
        $this->assertArrayNotHasKey('info@acme-site.test', $x['names']);  // its text is an address, not a name
        $this->assertEqualsCanonicalizing(['+61 2 9999 1234', '(02) 9888 7777'], $x['phones']); // the number inside Bob's schema.org data belongs to Bob, not the page
        $this->assertSame([['name' => 'Bob Smith', 'email' => 'bob@acme-site.test', 'phone' => '+61 400 111 222']], $x['people']);
        $hrefs = array_column($x['links'], 'href');
        $this->assertContains('https://acme-site.test/contact', $hrefs);
        $this->assertContains('https://acme-site.test/about/team.html', $hrefs); // relative to the page
        $this->assertNotContains('#top', $hrefs);
    }

    public function test_only_name_shaped_text_becomes_a_name(): void
    {
        $this->assertSame('Jane Doe', PageExtractor::asName('Jane Doe'));
        $this->assertSame("Anne-Marie O'Neil", PageExtractor::asName("Anne-Marie O'Neil"));
        foreach (['Contact us', 'email me', 'jane doe', 'Room 12 Office', 'Jane', 'Jane@x.com', 'Send an email to our sales team now'] as $not) {
            $this->assertNull(PageExtractor::asName($not), $not);
        }
    }

    // ------------------------------------------------------------------ a whole site

    protected function acmeSite(): array
    {
        return [
            '/robots.txt' => "User-agent: *\nDisallow: /private\n",
            '/' => '<html><body>
                <a href="/contact-us">Contact us</a> <a href="/about/team">Our team</a> <a href="/blog/post">Blog</a>
                <a href="/private/contact">Contact (private)</a> <a href="/moved">Contact moved</a> <a href="/files/contact.pdf">Contact brochure</a>
                <a href="https://other.test/contact">Partner contact</a><p>Welcome. Email: hello@acme-site.test</p></body></html>',
            '/contact-us' => '<html><body><a href="mailto:jane@acme-site.test">Jane Doe</a><p>Phone: +61 2 9999 1234</p></body></html>',
            '/about/team' => '<html><body><script type="application/ld+json">{"@type":"Person","name":"Bob Smith","email":"mailto:bob@acme-site.test","telephone":"+61 400 111 222"}</script>
                <p>Press: info [at] acme-site [dot] test</p></body></html>',
            '/moved' => ['status' => 302, 'headers' => ['Location' => 'https://evil.test/steal']],
        ];
    }

    public function test_a_search_reads_contact_pages_adds_people_not_subscribed_and_logs_every_page(): void
    {
        $this->site($this->acmeSite());

        $stats = $this->crawl($this->domain());

        $this->assertSame(3, $stats['pages']);  // the start page, the team page and the contact page
        $this->assertSame(4, $stats['added']);
        $this->assertSame(2, $stats['unread']); // the private page (robots.txt) and the page that redirects away

        $people = Person::withoutGlobalScopes()->orderBy('email')->get();
        $this->assertSame(['bob@acme-site.test', 'hello@acme-site.test', 'info@acme-site.test', 'jane@acme-site.test'], $people->pluck('email')->all());
        $this->assertSame([false], $people->pluck('is_subscribed')->unique()->all()); // nobody here has agreed to marketing
        $this->assertSame(['scrape'], $people->pluck('source')->unique()->all());
        $jane = $people->firstWhere('email', 'jane@acme-site.test');
        $this->assertSame(['Jane', 'Doe', '+61 2 9999 1234'], [$jane->first_name, $jane->last_name, $jane->phone]); // the lone address and number belong together
        $bob = $people->firstWhere('email', 'bob@acme-site.test');
        $this->assertSame(['Bob', 'Smith', '+61 400 111 222'], [$bob->first_name, $bob->last_name, $bob->phone]);

        // the log: one line per page, in order, and one per person, all labelled with the website
        $fetched = $this->logs('FETCHED');
        $this->assertSame(['https://acme-site.test', 'https://acme-site.test/about/team', 'https://acme-site.test/contact-us'], $fetched->pluck('source_url')->all());
        $this->assertSame(['acme-site.test'], ScrapeLog::withoutGlobalScopes()->pluck('domain')->unique()->all());
        $this->assertSame(['Crawler'], ScrapeLog::withoutGlobalScopes()->pluck('scraper')->unique()->all());
        $this->assertStringContainsString('found 1 email', $fetched->first()->message);
        $this->assertStringContainsString('robots.txt', $this->logs('BLOCKED')->sole()->message);
        $this->assertSame('https://acme-site.test/private/contact', $this->logs('BLOCKED')->sole()->source_url);
        $this->assertStringContainsString('another website (evil.test)', $this->logs('UNREACHABLE')->sole()->message);
        $this->assertSame(4, $this->logs('ADDED')->count());

        // polite: it introduced itself, read robots.txt first, and never went where it was told not to
        Http::assertSent(fn (Request $r) => $r->hasHeader('User-Agent', 'MarketingContactBot/1.0'));
        Http::assertSentCount(5); // robots.txt, the start page, team, contact-us, and the redirect that was not followed
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/private') || str_contains($r->url(), 'evil.test') || str_contains($r->url(), '/blog') || str_contains($r->url(), '.pdf') || str_contains($r->url(), 'other.test'));
    }

    public function test_a_second_search_finds_the_same_people_and_adds_nobody_twice(): void
    {
        $this->site($this->acmeSite());
        $this->crawl($this->domain());

        $stats = $this->crawl(ScrapeDomain::withoutGlobalScopes()->first());

        $this->assertSame([0, 0], [$stats['added'], $stats['updated']]);
        $this->assertSame(4, Person::withoutGlobalScopes()->count());
        $this->assertSame(4, $this->logs('SKIPPED')->count());
        $this->assertStringContainsString('Already in People', $this->logs('SKIPPED')->first()->message);
    }

    public function test_the_same_address_on_two_pages_is_only_taken_once_in_a_search(): void
    {
        $this->site([
            '/' => '<a href="/contact">Contact</a> hello@acme-site.test',
            '/contact' => '<p>Write to hello@acme-site.test</p>',
        ]);

        $stats = $this->crawl($this->domain());

        $this->assertSame(2, $stats['pages']);
        $this->assertSame(1, $stats['added']);
        $this->assertSame(1, $this->logs('ADDED')->count());
        $this->assertStringContainsString('nothing new found', $this->logs('FETCHED')->last()->message);
    }

    public function test_pages_are_limited_and_the_most_contact_like_are_chosen(): void
    {
        $links = collect(range(1, 12))->map(fn ($i) => '<a href="/contact-'.$i.'">Contact '.$i.'</a>')->implode(' ');
        $routes = ['/' => $links.'<a href="/team">Our team and leadership</a>', '/team' => 'x'];
        foreach (range(1, 12) as $i) {
            $routes['/contact-'.$i] = 'x';
        }
        $this->site($routes);
        $this->settings(['max_pages' => 3]);

        $stats = $this->crawl($this->domain());

        $this->assertSame(3, $stats['pages']); // the start page and two others, never more
        $this->assertSame(3, $this->logs('FETCHED')->count());
        $this->assertSame('https://acme-site.test/team', $this->logs('FETCHED')[1]->source_url); // two people-words beat one
    }

    public function test_when_the_start_page_links_to_nothing_useful_common_contact_pages_are_tried(): void
    {
        $this->site(['/' => '<p>Home</p>', '/contact' => '<p>sales@acme-site.test</p>']);

        $stats = $this->crawl($this->domain());

        $this->assertSame(2, $stats['pages']);
        $this->assertSame(1, $stats['added']);
        $this->assertGreaterThan(0, $this->logs('UNREACHABLE')->count()); // the guesses that do not exist are in the log too, with the reason
        $this->assertStringContainsString('HTTP 404', $this->logs('UNREACHABLE')->first()->message);
    }

    // ------------------------------------------------------------------ the settings

    public function test_own_domain_only_and_skip_role_addresses_leave_addresses_out_and_say_so(): void
    {
        $this->site(['/' => '<p>info@acme-site.test, jane.k@acme-site.test, jane.k@gmail.com, tech@vendor.test</p>']);
        $this->settings(['own_domain_only' => true, 'skip_role_emails' => true]);

        $this->crawl($this->domain());

        $this->assertSame(['jane.k@acme-site.test'], Person::withoutGlobalScopes()->pluck('email')->all());
        $this->assertStringContainsString('3 left out by the settings', $this->logs('FETCHED')->sole()->message);
    }

    public function test_what_every_person_must_have_applies_to_what_the_crawler_finds(): void
    {
        $this->site(['/' => '<p>Email: a@acme-site.test</p><p>Phone: +61 2 9999 1234</p><p>Write: b@acme-site.test</p>']);
        $this->settings(['accept' => 'BOTH']);

        $stats = $this->crawl($this->domain());

        $this->assertSame(0, $stats['added']);
        $this->assertSame(2, $this->logs('SKIPPED')->where('message', 'It has no phone number.')->count()); // and the lone number has no address
        $this->assertSame(0, Person::withoutGlobalScopes()->count());
    }

    // ------------------------------------------------------------------ things going wrong

    public function test_a_site_that_refuses_robots_txt_is_left_alone(): void
    {
        $this->site(['/robots.txt' => ['status' => 403, 'body' => 'no']]);

        $stats = $this->crawl($this->domain());

        $this->assertSame([0, 1], [$stats['pages'], $stats['unread']]);
        $this->assertStringContainsString('does not allow crawlers', $this->logs('BLOCKED')->sole()->message);
        Http::assertSentCount(1); // only robots.txt was asked for
    }

    public function test_a_robots_txt_that_disallows_everything_stops_the_search(): void
    {
        $this->site(['/robots.txt' => "User-agent: *\nDisallow: /\n", '/' => 'hello@acme-site.test']);

        $stats = $this->crawl($this->domain());

        $this->assertSame(0, $stats['pages']);
        $this->assertSame(0, Person::withoutGlobalScopes()->count());
        $this->assertStringContainsString('robots.txt', $this->logs('BLOCKED')->sole()->message);
    }

    public function test_a_site_that_is_down_is_logged_and_tried_again_next_time(): void
    {
        $this->site(['/robots.txt' => ['status' => 503, 'body' => 'busy']]);

        $stats = $this->crawl($this->domain());

        $this->assertSame(0, $stats['pages']);
        $this->assertStringContainsString('tried again next time', $this->logs('UNREACHABLE')->sole()->message);
    }

    public function test_something_that_is_not_a_web_page_is_not_read(): void
    {
        $this->site(['/' => ['body' => '%PDF-1.4 hello@acme-site.test', 'type' => 'application/pdf'], '/robots.txt' => ['status' => 404]]);

        $stats = $this->crawl($this->domain());

        $this->assertSame(0, $stats['pages']);
        $this->assertSame(0, Person::withoutGlobalScopes()->count());
        $this->assertStringContainsString('not a web page', $this->logs('UNREACHABLE')->first()->message);
    }

    public function test_addresses_that_point_at_private_networks_are_never_fetched(): void
    {
        config(['services.outbound.allow_private' => false]);
        $this->site(['/' => 'x']);

        $stats = $this->crawl($this->domain('127.0.0.1'));

        $this->assertSame(0, $stats['pages']);
        $this->assertStringContainsString('Private or local addresses are not allowed', $this->logs('UNREACHABLE')->sole()->message);
        Http::assertNothingSent();
    }

    public function test_a_redirect_within_the_same_site_is_followed(): void
    {
        $this->site(['/' => ['status' => 301, 'headers' => ['Location' => '/home']], '/home' => '<p>boss@acme-site.test</p>']);

        $stats = $this->crawl($this->domain());

        $this->assertSame(1, $stats['pages']);
        $this->assertSame(1, $stats['added']);
        $this->assertSame('https://acme-site.test/home', $this->logs('FETCHED')->sole()->source_url);
    }

    public function test_the_search_works_for_a_company_without_anyone_signed_in_and_never_touches_another(): void
    {
        $other = Company::create(['name' => 'Other']);
        (new Person())->forceFill(['company_id' => $other->id, 'email' => 'hello@acme-site.test', 'is_subscribed' => true])->save(); // the same address, at another company
        $this->site(['/' => '<p>hello@acme-site.test</p>']);

        $this->crawl($this->domain());

        $this->assertSame(2, Person::withoutGlobalScopes()->where('email', 'hello@acme-site.test')->count()); // one each, never merged
        $this->assertTrue(Person::withoutGlobalScopes()->where('company_id', $other->id)->value('is_subscribed')); // theirs was not touched
        $this->assertFalse(Person::withoutGlobalScopes()->where('company_id', $this->company->id)->value('is_subscribed'));
        $this->assertSame([$this->company->id], ScrapeLog::withoutGlobalScopes()->pluck('company_id')->unique()->all());
    }
}
