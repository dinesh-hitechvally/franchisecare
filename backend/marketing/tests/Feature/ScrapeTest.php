<?php

namespace Tests\Feature;

use App\Enums\ScrapeStatus;
use App\Models\Company;
use App\Models\PeopleList;
use App\Models\Person;
use App\Models\PersonSource;
use App\Models\ScrapeLog;
use App\Models\Tag;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Services\Scrape\ScrapeIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** What happens to a person the crawler found: added not subscribed, or only completed, and one line in the scraping log either way. */
class ScrapeTest extends TestCase
{
    use RefreshDatabase;

    protected array $h;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/register', ['company_name' => 'Acme', 'name' => 'Olive', 'email' => 'o@acme.com', 'password' => 'password123', 'password_confirmation' => 'password123'])->assertOk()->json('token');
        $this->h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $this->company = Company::firstOrFail();
        Queue::fake();
    }

    /** What the crawler hands over for each person it found; returns how many ended up in each state. */
    protected function intake(array $people, ?string $domain = null): array
    {
        $this->company->refresh();
        $results = ScrapeIntake::ingest($this->company, $people, 'Crawler', $domain);
        $count = collect($results)->countBy('status');

        return ['added' => $count['ADDED'] ?? 0, 'updated' => $count['UPDATED'] ?? 0, 'skipped' => $count['SKIPPED'] ?? 0, 'failed' => $count['FAILED'] ?? 0, 'results' => $results];
    }

    protected function dashboard(string $method, string $uri, array $data = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, $uri, $data, $this->h);
    }

    protected function settings(array $over = [])
    {
        return $this->dashboard('PUT', '/api/scrape/settings', $over + [
            'enabled' => true, 'tag_ids' => [], 'list_ids' => [], 'update_existing' => true, 'run_workflows' => false, 'accept' => 'EMAIL',
            'blocked_domains' => [], 'allowed_domains' => [], 'blocked_sites' => [], 'crawl_every' => 'OFF', 'max_pages' => 8, 'skip_role_emails' => false, 'own_domain_only' => false,
            'search_keywords' => [], 'follow_links' => true, 'discovery_per_run' => 50,
        ]);
    }

    protected function tag(string $name): Tag
    {
        $tag = (new Tag())->forceFill(['company_id' => $this->company->id, 'name' => $name, 'color' => '#3f51b5']);
        $tag->save();

        return $tag;
    }

    protected function peopleList(string $name): PeopleList
    {
        $list = (new PeopleList())->forceFill(['company_id' => $this->company->id, 'name' => $name]);
        $list->save();

        return $list;
    }

    protected function person(array $values): Person
    {
        $person = (new Person())->forceFill(['company_id' => $this->company->id] + $values);
        $person->save();

        return $person;
    }

    // ------------------------------------------------------------------ people arriving

    public function test_a_found_person_is_added_not_subscribed_and_logged(): void
    {
        $r = $this->intake([['email' => 'Ann@Example.com', 'first_name' => 'Ann', 'last_name' => 'Lee', 'phone' => '+61400111222', 'source_url' => 'https://example.com/team']], 'example.com');

        $this->assertSame([1, 0, 0, 0], [$r['added'], $r['updated'], $r['skipped'], $r['failed']]);
        $ann = Person::where('email', 'ann@example.com')->sole();
        $this->assertSame(['Ann', 'Lee', 'scrape', false], [$ann->first_name, $ann->last_name, $ann->source, $ann->is_subscribed]); // they have not agreed to marketing
        $this->assertSame('https://example.com/team', PersonSource::where('person_id', $ann->id)->where('platform', 'scrape')->value('external_id'));

        $log = ScrapeLog::sole();
        $this->assertSame(['ADDED', 'ann@example.com', 'Ann Lee', 'Crawler', 'example.com', 'https://example.com/team', $ann->id], [$log->status->value, $log->email, $log->name, $log->scraper, $log->domain, $log->source_url, $log->person_id]);
    }

    public function test_the_tags_and_lists_from_the_settings_are_applied(): void
    {
        $tag = $this->tag('Scraped');
        $list = $this->peopleList('Cold leads');
        $this->settings(['tag_ids' => [$tag->id], 'list_ids' => [$list->id]])->assertOk();

        $this->assertSame(2, $this->intake([['email' => 'a@x.com'], ['email' => 'b@x.com']])['added']);

        $this->assertSame(2, Person::whereHas('tags', fn ($q) => $q->where('tags.id', $tag->id))->count());
        $this->assertSame(2, Person::whereHas('lists', fn ($q) => $q->where('people_lists.id', $list->id))->count());
    }

    public function test_someone_already_known_is_completed_never_overwritten_and_keeps_their_subscription(): void
    {
        $this->person(['email' => 'bob@x.com', 'first_name' => 'Bob', 'is_subscribed' => true]);
        $this->person(['email' => 'cat@x.com', 'is_subscribed' => false]);

        $r = $this->intake([
            ['email' => 'bob@x.com', 'first_name' => 'Robert', 'last_name' => 'Day', 'phone' => '+61400999888'], // new last name and phone, but the first name stays
            ['email' => 'cat@x.com', 'first_name' => 'Cat'],
            ['email' => 'bob@x.com'],                                                                           // again: nothing new
        ]);

        $this->assertSame([0, 2, 1], [$r['added'], $r['updated'], $r['skipped']]);
        $bob = Person::where('email', 'bob@x.com')->sole();
        $this->assertSame(['Bob', 'Day', '+61400999888', true], [$bob->first_name, $bob->last_name, $bob->phone, $bob->is_subscribed]);
        $this->assertFalse(Person::where('email', 'cat@x.com')->sole()->is_subscribed); // never re-subscribed either
    }

    public function test_with_update_existing_off_only_tags_and_lists_are_added(): void
    {
        $tag = $this->tag('Scraped');
        $this->settings(['update_existing' => false, 'tag_ids' => [$tag->id]])->assertOk();
        $this->person(['email' => 'bob@x.com']);

        $this->assertSame(1, $this->intake([['email' => 'bob@x.com', 'first_name' => 'Bob']])['updated']);

        $bob = Person::where('email', 'bob@x.com')->sole();
        $this->assertNull($bob->first_name);
        $this->assertSame(1, $bob->tags()->count());
    }

    public function test_unusable_rows_are_skipped_and_logged_with_the_reason(): void
    {
        $this->settings(['blocked_domains' => ['@Blocked.com ', 'mailinator.com']])->assertOk();

        $r = $this->intake([
            ['first_name' => 'No email'],
            ['email' => 'not-an-email'],
            ['email' => 'x@blocked.com'],
            ['email' => 'y@mail.mailinator.com'], // a sub-domain of a blocked domain
            ['phone' => '+61400111222'],           // a phone alone is not enough by default
            ['email' => 'ok@x.com', 'source_url' => 'javascript:alert(1)'],
        ]);

        $this->assertSame([1, 5], [$r['added'], $r['skipped']]);
        $this->assertSame(1, Person::count());
        $this->assertNull(ScrapeLog::where('email', 'ok@x.com')->value('source_url')); // only web addresses are kept
        $this->assertStringContainsString('blocked', (string) ScrapeLog::where('email', 'x@blocked.com')->value('message'));
        $this->assertSame(5, ScrapeLog::where('status', 'SKIPPED')->count());
    }

    // ------------------------------------------------------------------ what every person must have

    public function test_phone_can_be_what_is_required(): void
    {
        $this->settings(['accept' => 'PHONE'])->assertOk();

        $r = $this->intake([
            ['phone' => '+61 400 111 222', 'first_name' => 'Pip'],     // phone only: accepted
            ['phone' => '(02) 9999-1234', 'email' => 'quinn@x.com'],  // both: accepted, and the email is kept
            ['email' => 'no-phone@x.com'],                           // no phone: skipped
            ['phone' => 'call me', 'email' => 'bad-phone@x.com'],    // not a phone number
        ]);

        $this->assertSame([2, 2], [$r['added'], $r['skipped']]);
        $pip = Person::where('phone', '+61 400 111 222')->sole();
        $this->assertNull($pip->email);
        $this->assertFalse($pip->is_subscribed);
        $this->assertSame('quinn@x.com', Person::where('phone', '(02) 9999-1234')->value('email'));
        $this->assertSame('It has no phone number.', ScrapeLog::where('email', 'no-phone@x.com')->value('message'));
        $this->assertSame('That is not a valid phone number.', ScrapeLog::where('email', 'bad-phone@x.com')->value('message'));
    }

    public function test_email_can_be_what_is_required_and_a_phone_that_comes_along_is_kept_only_when_valid(): void
    {
        $r = $this->intake([
            ['email' => 'a@x.com', 'phone' => '+61400111222'],
            ['email' => 'b@x.com', 'phone' => 'not a number'], // the person is fine; the bad phone is just left out
            ['phone' => '+61400999888'],                       // no email: skipped
        ]);

        $this->assertSame([2, 1], [$r['added'], $r['skipped']]);
        $this->assertSame('+61400111222', Person::where('email', 'a@x.com')->value('phone'));
        $this->assertNull(Person::where('email', 'b@x.com')->value('phone'));
        $this->assertSame('It has no email address.', ScrapeLog::where('phone', '+61400999888')->value('message'));
    }

    public function test_both_can_be_what_is_required(): void
    {
        $this->settings(['accept' => 'BOTH'])->assertOk();

        $r = $this->intake([
            ['email' => 'full@x.com', 'phone' => '+61400111222'],
            ['email' => 'only-email@x.com'],
            ['phone' => '+61400999888'],
            ['email' => 'bad', 'phone' => '+61400555444'],
        ]);

        $this->assertSame([1, 3], [$r['added'], $r['skipped']]);
        $this->assertSame(['full@x.com'], Person::pluck('email')->all());
        $this->assertSame('It has no phone number.', ScrapeLog::where('email', 'only-email@x.com')->value('message'));
        $this->assertSame('It has no email address.', ScrapeLog::where('phone', '+61400999888')->value('message'));
        $this->assertSame('That is not a valid email address.', ScrapeLog::where('email', 'bad')->value('message'));
    }

    public function test_either_an_email_or_a_phone_is_enough(): void
    {
        $this->settings(['accept' => 'EITHER'])->assertOk();

        $r = $this->intake([
            ['email' => 'only-email@x.com'],
            ['phone' => '+61400111222'],
            ['email' => 'both@x.com', 'phone' => '+61400999888'],
            ['first_name' => 'Nothing'],
            ['email' => 'bad', 'phone' => 'call me'], // neither is usable
        ]);

        $this->assertSame([3, 2], [$r['added'], $r['skipped']]);
        $this->assertSame('It has no email address or phone number.', ScrapeLog::where('name', 'Nothing')->value('message'));
        $this->assertSame(1, Person::whereNull('email')->count()); // the phone-only person
    }

    public function test_someone_known_only_by_phone_is_found_and_completed_when_they_come_with_an_email(): void
    {
        $this->settings(['accept' => 'PHONE'])->assertOk();
        $this->assertSame(1, $this->intake([['phone' => '+61400111222']])['added']);

        $this->assertSame(1, $this->intake([['phone' => '+61400111222', 'email' => 'now@x.com', 'first_name' => 'Now']])['updated']);

        $this->assertSame(1, Person::count());
        $this->assertSame(['now@x.com', 'Now'], [Person::sole()->email, Person::sole()->first_name]);
    }

    // ------------------------------------------------------------------ allowed and blocked domains

    public function test_with_allowed_email_domains_only_those_are_added(): void
    {
        $this->settings(['allowed_domains' => ['Acme.com', 'https://www.partner.org/about']])->assertOk();

        $r = $this->intake([
            ['email' => 'a@acme.com'],
            ['email' => 'b@mail.acme.com'],     // a sub-domain of an allowed domain
            ['email' => 'c@partner.org'],
            ['email' => 'd@gmail.com'],         // not on the list
            ['email' => 'e@notacme.com'],       // looks similar, is not a sub-domain
            ['email' => 'f@acme.com.evil.test'], // neither
            ['phone' => '+61400111222'],        // no email, so it cannot be on an allowed domain
        ]);

        $this->assertSame([3, 4], [$r['added'], $r['skipped']]);
        $this->assertEqualsCanonicalizing(['a@acme.com', 'b@mail.acme.com', 'c@partner.org'], Person::pluck('email')->all());
        $this->assertSame('The email domain gmail.com is not one of the allowed domains in Scrap settings.', ScrapeLog::where('email', 'd@gmail.com')->value('message'));
        $this->assertSame('It has no email address.', ScrapeLog::where('phone', '+61400111222')->value('message')); // the plain "must have an email" rule speaks first
    }

    public function test_the_blocked_list_still_wins_over_the_allowed_list(): void
    {
        $this->settings(['allowed_domains' => ['acme.com'], 'blocked_domains' => ['spam.acme.com']])->assertOk();

        $r = $this->intake([['email' => 'a@acme.com'], ['email' => 'b@spam.acme.com']]);

        $this->assertSame([1, 1], [$r['added'], $r['skipped']]);
        $this->assertStringContainsString('blocked', ScrapeLog::where('email', 'b@spam.acme.com')->value('message'));
    }

    public function test_with_allowed_domains_a_person_without_an_email_is_never_added(): void
    {
        $this->settings(['allowed_domains' => ['acme.com'], 'accept' => 'PHONE'])->assertOk();

        $r = $this->intake([['phone' => '+61400111222', 'first_name' => 'Pip'], ['phone' => '+61400999888', 'email' => 'ok@acme.com']]);

        $this->assertSame([1, 1], [$r['added'], $r['skipped']]);
        $this->assertSame('It has no email address, so it cannot be on an allowed domain.', ScrapeLog::where('phone', '+61400111222')->value('message'));
    }

    // ------------------------------------------------------------------ workflows

    public function test_workflows_start_only_when_the_setting_says_so(): void
    {
        $workflow = (new Workflow())->forceFill(['company_id' => $this->company->id, 'name' => 'Welcome', 'status' => 'ACTIVE', 'trigger_type' => 'person_created', 'trigger_config' => [], 'steps' => [['type' => 'wait', 'config' => ['amount' => 1, 'unit' => 'days']]]]);
        $workflow->save();

        $this->intake([['email' => 'quiet@x.com']]);
        $this->assertSame(0, WorkflowRun::where('workflow_id', $workflow->id)->count()); // a big scrape does not email everyone by surprise

        $this->settings(['run_workflows' => true])->assertOk();
        $this->intake([['email' => 'loud@x.com']]);
        $this->assertSame(1, WorkflowRun::where('workflow_id', $workflow->id)->count());
    }

    // ------------------------------------------------------------------ the log

    public function test_the_log_is_filterable_and_summarised(): void
    {
        $this->intake([['email' => 'ann@x.com', 'first_name' => 'Ann', 'source_url' => 'https://a.test/p'], ['email' => 'bob@x.com'], ['email' => 'nope']], 'a.test');
        $this->intake([['email' => 'ann@x.com']], 'b.test'); // seen again: skipped
        ScrapeIntake::log($this->company, ScrapeStatus::Fetched, ['source_url' => 'https://a.test/team', 'scraper' => 'Crawler', 'domain' => 'a.test', 'message' => 'Read the page.']);
        ScrapeIntake::log($this->company, ScrapeStatus::Blocked, ['source_url' => 'https://b.test/x', 'scraper' => 'Crawler', 'domain' => 'b.test', 'message' => 'Not read.']);

        $all = $this->dashboard('GET', '/api/scrape/logs')->assertOk();
        $this->assertSame(6, $all->json('total'));
        $this->assertSame('b.test', $all->json('data.0.domain')); // newest first

        $this->assertSame(2, $this->dashboard('GET', '/api/scrape/logs?status=SKIPPED')->json('total'));
        $this->assertSame(1, $this->dashboard('GET', '/api/scrape/logs?status=FETCHED')->json('total'));
        $this->assertSame(1, $this->dashboard('GET', '/api/scrape/logs?search=a.test/p')->json('total'));
        $this->assertSame(2, $this->dashboard('GET', '/api/scrape/logs?search=ann')->json('total'));
        $this->assertSame(4, $this->dashboard('GET', '/api/scrape/logs?domain=a.test')->json('total'));
        $this->assertSame(0, $this->dashboard('GET', '/api/scrape/logs?from=2999-01-01')->json('total'));
        $this->dashboard('GET', '/api/scrape/logs?status=BOGUS')->assertStatus(422);
        $this->dashboard('GET', '/api/scrape/logs?status=REFUSED')->assertStatus(422); // that status no longer exists

        $this->dashboard('GET', '/api/scrape/summary')->assertOk()->assertJson([
            'added' => 2, 'updated' => 0, 'skipped' => 2, 'failed' => 0, 'fetched' => 1, 'not_read' => 1, 'total' => 6, 'domains' => ['a.test', 'b.test'],
        ]);
    }

    public function test_nothing_crosses_companies(): void
    {
        $this->intake([['email' => 'a@x.com']]);

        $this->app['auth']->forgetGuards();
        $other = $this->postJson('/api/register', ['company_name' => 'Other', 'name' => 'Pat', 'email' => 'p@other.com', 'password' => 'password123', 'password_confirmation' => 'password123'])->json('token');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/scrape/logs', ['Authorization' => 'Bearer '.$other, 'Accept' => 'application/json'])->assertOk()->assertJsonCount(0, 'data');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/scrape/summary', ['Authorization' => 'Bearer '.$other, 'Accept' => 'application/json'])->assertOk()->assertJson(['total' => 0, 'domains' => []]);
    }

    public function test_old_log_lines_are_removed_by_the_nightly_clean_up(): void
    {
        $this->intake([['email' => 'a@x.com'], ['email' => 'b@x.com']]);
        ScrapeLog::query()->where('email', 'a@x.com')->update(['created_at' => now()->subDays(400)]);

        $this->artisan('data:prune')->assertSuccessful();

        $this->assertSame(['b@x.com'], ScrapeLog::pluck('email')->all());
    }

    public function test_there_is_no_endpoint_for_outside_scrapers(): void
    {
        $key = $this->postJson('/api/api-keys', ['name' => 'Spider'], $this->h)->assertCreated()->json('key');
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/scrape/people', ['people' => [['email' => 'a@x.com']]], ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json'])->assertNotFound();
        $this->assertSame(0, Person::count());
    }

    // ------------------------------------------------------------------ settings

    public function test_settings_are_saved_and_cleaned(): void
    {
        $tag = $this->tag('Scraped');

        $r = $this->settings([
            'tag_ids' => [$tag->id, $tag->id],
            'blocked_domains' => ['@Spam.com', ' spam.com ', '', 'junk.org'],
            'allowed_domains' => ['Acme.com', '@acme.com', 'https://www.partner.org/team?x=1'],
            'blocked_sites' => ['HTTPS://www.Evil.test/', 'evil.test', 'bad.example'],
            'crawl_every' => 'WEEKLY', 'max_pages' => 12, 'skip_role_emails' => true, 'own_domain_only' => true, 'accept' => 'EITHER',
        ])->assertOk();

        $this->assertSame([$tag->id], $r->json('tag_ids'));
        $this->assertSame(['spam.com', 'junk.org'], $r->json('blocked_domains'));
        $this->assertSame(['acme.com', 'partner.org'], $r->json('allowed_domains'));
        $this->assertSame(['evil.test', 'bad.example'], $r->json('blocked_sites'));
        $this->assertSame(['WEEKLY', 12, true, true, 'EITHER'], [$r->json('crawl_every'), $r->json('max_pages'), $r->json('skip_role_emails'), $r->json('own_domain_only'), $r->json('accept')]);
        $this->assertArrayNotHasKey('endpoint', $r->json()); // no address for outside scrapers any more
        $this->dashboard('GET', '/api/scrape/settings')->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('allowed_domains', ['acme.com', 'partner.org']);
    }

    public function test_settings_refuse_things_that_make_no_sense(): void
    {
        $this->settings(['tag_ids' => [999]])->assertStatus(422)->assertJsonValidationErrors('tag_ids');
        $this->settings(['list_ids' => [999]])->assertStatus(422)->assertJsonValidationErrors('list_ids');
        $this->settings(['accept' => 'ANYONE'])->assertStatus(422)->assertJsonValidationErrors('accept');
        $this->settings(['crawl_every' => 'HOURLY'])->assertStatus(422)->assertJsonValidationErrors('crawl_every');
        $this->settings(['max_pages' => 0])->assertStatus(422)->assertJsonValidationErrors('max_pages');
        $this->settings(['max_pages' => 31])->assertStatus(422)->assertJsonValidationErrors('max_pages');
        $this->dashboard('GET', '/api/scrape/settings')->assertJsonPath('accept', 'EMAIL')->assertJsonPath('crawl_every', 'OFF');
    }

    public function test_only_admins_change_the_settings_but_anyone_can_read_the_log(): void
    {
        $this->postJson('/api/users', ['name' => 'Vic', 'email' => 'vic@acme.com', 'password' => 'password123', 'role' => 'VIEWER'], $this->h)->assertCreated();
        $this->postJson('/api/users', ['name' => 'Ed', 'email' => 'ed@acme.com', 'password' => 'password123', 'role' => 'EDITOR'], $this->h)->assertCreated();

        foreach (['vic@acme.com', 'ed@acme.com'] as $email) {
            $this->app['auth']->forgetGuards();
            $token = $this->postJson('/api/login', ['email' => $email, 'password' => 'password123'])->json('token');
            $this->app['auth']->forgetGuards();
            $h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];

            $this->getJson('/api/scrape/logs', $h)->assertOk();
            $this->getJson('/api/scrape/settings', $h)->assertOk();
            $this->app['auth']->forgetGuards();
            $this->putJson('/api/scrape/settings', ['enabled' => false], $h)->assertForbidden();
        }
    }
}
