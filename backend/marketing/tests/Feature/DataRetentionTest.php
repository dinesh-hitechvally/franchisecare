<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The nightly clean-up deletes what is older than the days set in config/retention.php, and nothing else. */
class DataRetentionTest extends TestCase
{
    use RefreshDatabase;

    protected int $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Acme'])->id;
        config(['retention.rules' => [
            'activity_logs' => ['days' => 30, 'tables' => ['activity_logs']],
            'click_events' => ['days' => 0, 'tables' => ['click_events']], // kept for ever
        ]]);
    }

    protected function activity(int $daysAgo, int $howMany = 1): void
    {
        for ($i = 0; $i < $howMany; $i++) {
            DB::table('activity_logs')->insert(['company_id' => $this->company, 'user_name' => 'Pat', 'action' => 'login', 'description' => 'Signed in', 'created_at' => now()->subDays($daysAgo)]);
        }
    }

    public function test_only_records_older_than_the_limit_are_deleted(): void
    {
        $this->activity(100, 3);
        $this->activity(31, 2);
        $this->activity(29, 2); // inside the limit
        $this->activity(0, 1);

        $this->artisan('data:prune')->assertSuccessful();

        $this->assertSame(3, DB::table('activity_logs')->count()); // the two from 29 days ago and the one from today
        $this->assertSame(0, DB::table('activity_logs')->where('created_at', '<', now()->subDays(30))->count());
    }

    public function test_a_dry_run_counts_but_deletes_nothing(): void
    {
        $this->activity(100, 4);

        $this->artisan('data:prune', ['--dry-run' => true])->expectsOutputToContain('would delete 4')->assertSuccessful();

        $this->assertSame(4, DB::table('activity_logs')->count());
    }

    public function test_zero_days_keeps_records_for_ever(): void
    {
        config(['retention.rules.activity_logs.days' => 0]);
        $this->activity(2000, 2);

        $this->artisan('data:prune')->expectsOutputToContain('kept for ever')->assertSuccessful();

        $this->assertSame(2, DB::table('activity_logs')->count());
    }

    public function test_a_big_backlog_is_deleted_in_chunks(): void
    {
        $this->activity(90, 250);
        $this->activity(1, 5);

        $this->artisan('data:prune', ['--chunk' => 100])->expectsOutputToContain('deleted 250')->assertSuccessful(); // 100 + 100 + 50

        $this->assertSame(5, DB::table('activity_logs')->count());
    }

    public function test_a_table_that_does_not_exist_is_skipped_instead_of_stopping_the_clean_up(): void
    {
        config(['retention.rules.nothing' => ['days' => 10, 'tables' => ['no_such_table', 'activity_logs']]]);
        $this->activity(50, 2);

        $this->artisan('data:prune')->assertSuccessful();

        $this->assertSame(0, DB::table('activity_logs')->count());
    }

    public function test_the_shipped_rules_keep_what_people_read_and_add_up(): void
    {
        $rules = collect(include base_path('config/retention.php'))->get('rules');

        foreach (['activity_logs', 'webhook_deliveries', 'automation_history'] as $name) {
            $this->assertGreaterThan(0, $rules[$name]['days'], $name); // operational records are cleaned up
        }
        foreach (['integration_syncs', 'person_sync_events', 'message_logs', 'click_events'] as $name) {
            $this->assertSame(0, $rules[$name]['days'], $name); // the connection totals and old campaign reports are counted from these
        }
        $this->assertNotContains('users_history', collect($rules)->pluck('tables')->flatten()->all()); // change history is never pruned
    }

    public function test_every_table_the_clean_up_deletes_from_can_be_found_by_date_without_reading_it_all(): void
    {
        foreach (collect(include base_path('config/retention.php'))->get('rules') as $name => $rule) {
            foreach ($rule['tables'] as $table) {
                $this->assertTrue(Schema::hasIndex($table, ['created_at']), "$table needs an index on created_at ($name)");
            }
        }
    }
}
