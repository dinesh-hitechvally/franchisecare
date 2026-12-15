<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Integration;
use App\Models\PeopleList;
use App\Models\Person;
use App\Models\PersonSource;
use App\Models\PersonSyncEvent;
use App\Services\Integrations\Importer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A page of customers is looked up together: a repeat sync of unchanged customers costs a handful of queries, and the result is the same as before. */
class ImporterEfficiencyTest extends TestCase
{
    use RefreshDatabase;

    protected Integration $integration;

    protected function setUp(): void
    {
        parent::setUp();
        $company = Company::create(['name' => 'Acme']);
        $this->integration = (new Integration())->forceFill([
            'company_id' => $company->id, 'provider' => 'stripe', 'name' => 'Shop', 'store_url' => 'https://api.stripe.com', 'status' => 'CONNECTED',
            'settings' => ['subscribe_mode' => 'consent'], 'secrets' => ['secret_key' => 'x'],
        ]);
        $this->integration->save();
    }

    protected function customers(int $n, int $from = 1): array
    {
        return array_map(fn ($i) => ['id' => "cus_$i", 'email' => "c$i@example.com", 'first_name' => "First$i", 'last_name' => "Last$i", 'phone' => null, 'consent' => 'subscribed', 'tags' => []], range($from, $from + $n - 1));
    }

    /** Imports a page and answers [stats, queries made]. */
    protected function import(array $customers, ?Importer $importer = null): array
    {
        $stats = ['fetched' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0];
        $importer ??= new Importer($this->integration);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $importer->import($customers, $stats);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$stats, $queries];
    }

    public function test_a_repeat_sync_of_unchanged_customers_costs_a_handful_of_queries(): void
    {
        [$first] = $this->import($this->customers(40));
        $this->assertSame(40, $first['created']);

        [$again, $queriesAgain] = $this->import($this->customers(40), new Importer($this->integration));

        $this->assertSame([0, 0, 40], [$again['created'], $again['updated'], $again['skipped']]); // nobody changed
        $this->assertLessThan(12, $queriesAgain, "$queriesAgain queries for 40 known customers (it used to be five each: 200)");
    }

    public function test_new_customers_cost_fewer_queries_than_the_fourteen_they_used_to(): void
    {
        [, $queries] = $this->import($this->customers(30));

        $this->assertLessThanOrEqual(30 * 11 + 25, $queries, "$queries queries for 30 new customers");
    }

    public function test_seeing_a_known_customer_again_is_still_recorded_in_one_query(): void
    {
        $this->import($this->customers(5));
        $before = PersonSource::withoutGlobalScope('company')->min('last_synced_at');

        $this->travel(2)->hours();
        $this->import($this->customers(5), new Importer($this->integration));

        $this->assertGreaterThan($before, PersonSource::withoutGlobalScope('company')->min('last_synced_at'));
        $this->assertSame(5, PersonSource::withoutGlobalScope('company')->where('platform', 'stripe')->count()); // still one row each
        $this->assertSame(5, PersonSyncEvent::withoutGlobalScope('company')->count()); // and no history line for "nothing happened"
    }

    public function test_the_same_customer_twice_on_one_page_is_one_person(): void
    {
        $page = [
            ['id' => 'cus_1', 'email' => 'dup@example.com', 'first_name' => null, 'last_name' => null, 'phone' => null, 'consent' => 'subscribed', 'tags' => []],
            ['id' => 'cus_1', 'email' => 'dup@example.com', 'first_name' => 'Dee', 'last_name' => 'Dup', 'phone' => '+61400111222', 'consent' => 'subscribed', 'tags' => []],
        ];

        [$stats] = $this->import($page);

        $this->assertSame([1, 1], [$stats['created'], $stats['updated']]); // made once, then completed with the details the second row had
        $person = Person::withoutGlobalScopes()->where('email', 'dup@example.com')->sole();
        $this->assertSame(['Dee', '+61400111222'], [$person->first_name, $person->phone]);
    }

    public function test_a_customer_with_only_a_phone_is_matched_by_phone(): void
    {
        $phoneOnly = [['id' => 'cus_9', 'email' => null, 'first_name' => 'Pia', 'last_name' => null, 'phone' => '+61400999000', 'consent' => 'none', 'tags' => []]];

        [$first] = $this->import($phoneOnly);
        [$again] = $this->import($phoneOnly, new Importer($this->integration));

        $this->assertSame(1, $first['created']);
        $this->assertSame([0, 1], [$again['created'], $again['skipped']]);
        $this->assertSame(1, Person::withoutGlobalScopes()->count());
    }

    public function test_the_connections_tag_and_list_are_added_once_and_a_new_one_reaches_people_already_here(): void
    {
        $list = tap((new PeopleList(['name' => 'Shoppers']))->forceFill(['company_id' => $this->integration->company_id]))->save();
        $this->integration->settings = ['subscribe_mode' => 'consent', 'list_id' => $list->id, 'tags' => ['VIP']];
        $this->integration->save();

        [$first] = $this->import($this->customers(10));
        $this->assertSame(10, $first['created']);
        $this->assertSame(10, DB::table('people_list_members')->count());
        $this->assertSame(20, DB::table('person_tag')->count()); // the platform's own tag and VIP
        $this->assertSame(20, DB::table('person_tag_history')->count()); // each tag given is still part of the history

        [$again] = $this->import($this->customers(10), new Importer($this->integration));
        $this->assertSame([0, 10], [$again['updated'], $again['skipped']]);
        $this->assertSame(20, DB::table('person_tag')->count()); // nothing added twice

        // a tag added to the connection later reaches the people who are already here
        $this->integration->settings = ['subscribe_mode' => 'consent', 'list_id' => $list->id, 'tags' => ['VIP', 'Spring']];
        $this->integration->save();
        [$later] = $this->import($this->customers(10), new Importer($this->integration));
        $this->assertSame(10, $later['updated']);
        $this->assertSame(30, DB::table('person_tag')->count());
    }

    public function test_a_change_on_the_platform_still_updates_the_person_and_says_so_in_their_history(): void
    {
        $this->import($this->customers(3));
        Person::withoutGlobalScopes()->where('email', 'c2@example.com')->update(['last_name' => null]); // someone who lacks a detail the platform has

        [$again] = $this->import($this->customers(3), new Importer($this->integration));

        $this->assertSame([1, 2], [$again['updated'], $again['skipped']]);
        $this->assertSame('Last2', Person::withoutGlobalScopes()->where('email', 'c2@example.com')->value('last_name'));
        $event = PersonSyncEvent::withoutGlobalScope('company')->where('action', 'UPDATED')->sole();
        $this->assertSame('stripe', $event->platform);
    }

    public function test_an_id_that_changes_on_the_platform_is_kept(): void
    {
        $this->import($this->customers(2));
        $changed = $this->customers(2);
        $changed[0]['id'] = 'cus_renamed';

        $this->import($changed, new Importer($this->integration));

        $this->assertSame('cus_renamed', PersonSource::withoutGlobalScope('company')->whereHas('person', fn ($q) => $q->where('email', 'c1@example.com'))->value('external_id'));
    }
}
