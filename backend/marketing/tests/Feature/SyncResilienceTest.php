<?php

namespace Tests\Feature;

use App\Jobs\SyncIntegrationJob;
use App\Models\Integration;
use App\Models\IntegrationSync;
use App\Services\Integrations\Syncs;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/** A sync that meets a temporary problem waits and carries on; a real problem fails at once; nothing stays "running" for ever. */
class SyncResilienceTest extends TestCase
{
    use RefreshDatabase;

    protected array $h;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.outbound.allow_private' => true]);
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/register', [
            'company_name' => 'Acme', 'name' => 'Owner', 'email' => 'o@x.com', 'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertOk()->json('token');
        $this->h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        Http::swap(new Factory());
    }

    /** A connected Stripe account whose customers answer with the given status. */
    protected function connection(int $customersStatus = 200): Integration
    {
        Http::fake(fn (Request $r) => match (true) {
            str_contains($r->url(), '/v1/account') => Http::response(['business_profile' => ['name' => 'Acme']]),
            default => $customersStatus === 200 ? Http::response(['data' => [], 'has_more' => false]) : Http::response(['error' => ['message' => 'no']], $customersStatus),
        });
        $this->postJson('/api/integrations', ['provider' => 'stripe', 'secret_key' => 'rk_test_abcdef123456', 'import_now' => false], $this->h)->assertStatus(201);

        return Integration::withoutGlobalScopes()->sole();
    }

    /** From now on every request to the platform is answered with this status (a fresh client: a second fake would not replace the first). */
    protected function platformAnswers(int $status): void
    {
        Http::swap(new Factory());
        Http::fake(fn () => Http::response([], $status));
    }

    /** A sync that has been started but not run (the queue is faked), and a worker job for it that reports to the given queue job. */
    protected function jobFor(Integration $integration, int $attempt, ?int $expectedRelease = null): SyncIntegrationJob
    {
        Queue::fake();
        config(['queue.default' => 'database']); // not the sync driver: here a job can be put back on the queue
        [$sync] = Syncs::start($integration, 'manual', true);

        $queued = Mockery::mock(Job::class);
        $queued->shouldReceive('attempts')->andReturn($attempt);
        $expectedRelease === null ? $queued->shouldNotReceive('release') : $queued->shouldReceive('release')->once()->with($expectedRelease);

        $job = new SyncIntegrationJob($sync->id);
        $job->setJob($queued);

        return $job;
    }

    public function test_a_busy_platform_makes_the_sync_wait_and_try_again(): void
    {
        $integration = $this->connection();
        $job = $this->jobFor($integration, attempt: 1, expectedRelease: 60);
        $this->platformAnswers(503); // the platform is having a problem

        $job->handle();

        $sync = IntegrationSync::withoutGlobalScope('company')->sole();
        $this->assertSame('running', $sync->status); // not failed: it will go on
        $this->assertStringContainsString('Temporary problem, trying again in 1 minute(s)', $sync->error);
    }

    public function test_each_try_waits_longer_and_the_last_one_gives_up(): void
    {
        $integration = $this->connection();
        $this->assertSame([60, 300, 900, 1800], (new SyncIntegrationJob(1))->backoff());

        $job = $this->jobFor($integration, attempt: 3, expectedRelease: 900); // the third try waits fifteen minutes
        $this->platformAnswers(429);
        $job->handle();
        $this->assertSame('running', IntegrationSync::withoutGlobalScope('company')->sole()->status);

        IntegrationSync::withoutGlobalScope('company')->delete();
        $last = $this->jobFor($integration, attempt: 5); // tries used up: no more waiting
        $this->platformAnswers(503);
        $last->handle();

        $sync = IntegrationSync::withoutGlobalScope('company')->sole();
        $this->assertSame('failed', $sync->status);
        $this->assertStringContainsString('had a problem', $sync->error);
        $this->assertSame('error', Integration::withoutGlobalScopes()->sole()->status);
    }

    public function test_a_real_problem_fails_at_once_without_waiting(): void
    {
        $integration = $this->connection();
        $job = $this->jobFor($integration, attempt: 1); // release() must not be called
        $this->platformAnswers(401); // the key was refused: waiting will not help

        $job->handle();

        $sync = IntegrationSync::withoutGlobalScope('company')->sole();
        $this->assertSame('failed', $sync->status);
        $this->assertStringContainsString('refused', $sync->error);
    }

    public function test_a_crashed_job_does_not_leave_the_sync_running_for_ever(): void
    {
        $integration = $this->connection();
        $job = $this->jobFor($integration, attempt: 1);

        $job->failed(new \RuntimeException('Maximum execution time exceeded'));

        $sync = IntegrationSync::withoutGlobalScope('company')->sole();
        $this->assertSame('failed', $sync->status);
        $this->assertStringContainsString('stopped unexpectedly: Maximum execution time exceeded', $sync->error);
        $this->assertSame('error', Integration::withoutGlobalScopes()->sole()->status);

        $job->failed(null); // a sync that already finished is left alone
        $this->assertStringContainsString('Maximum execution time', IntegrationSync::withoutGlobalScope('company')->sole()->error);
    }

    public function test_only_one_sync_runs_per_connection_and_the_start_lock_is_always_let_go(): void
    {
        $integration = $this->connection();
        Queue::fake();

        [$first, $started] = Syncs::start($integration, 'manual');
        [$second, $startedAgain] = Syncs::start($integration, 'manual');

        $this->assertSame([true, false], [$started, $startedAgain]);
        $this->assertSame($first->id, $second->id); // the second click gets the sync that is already running
        $this->assertSame(1, IntegrationSync::withoutGlobalScope('company')->count());
        $this->assertTrue(Cache::lock('integration-sync-start:'.$integration->id, 1)->get()); // nothing keeps the next start waiting
    }
}
