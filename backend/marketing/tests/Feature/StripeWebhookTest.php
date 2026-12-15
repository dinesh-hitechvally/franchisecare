<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\Person;
use App\Models\PersonPurchase;
use App\Models\PersonSource;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Services\Integrations\StripeWebhooks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Stripe tells us as things happen: customers appear at once, and payments record purchases and start workflows. */
class StripeWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected const SECRET = 'whsec_abcdefghijklmnopqrstuvwxyz123456';

    protected array $h;

    protected Integration $connection;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.outbound.allow_private' => true, 'app.url' => 'http://app.test']);
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/register', ['company_name' => 'Acme', 'name' => 'Owner', 'email' => 'o@x.com', 'password' => 'password123', 'password_confirmation' => 'password123'])->assertOk()->json('token');
        $this->h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        Http::swap(new Factory());
        Http::fake(fn (Request $r) => str_contains($r->url(), '/v1/account') ? Http::response(['business_profile' => ['name' => 'Acme']]) : Http::response(['data' => [], 'has_more' => false]));
        $this->postJson('/api/integrations', ['provider' => 'stripe', 'secret_key' => 'rk_test_abcdef123456', 'import_now' => false], $this->h)->assertStatus(201);
        $this->connection = Integration::withoutGlobalScopes()->sole();
        Queue::fake(); // workflows are started, not run
    }

    /** Posts an event signed the way Stripe signs it. */
    protected function event(array $event, ?string $secret = self::SECRET, ?int $time = null, ?string $token = null)
    {
        $payload = json_encode($event);
        $time ??= time();
        $signature = hash_hmac('sha256', $time.'.'.$payload, $secret ?? 'x');
        $url = '/api/hooks/stripe/'.$this->connection->id.'/'.($token ?? StripeWebhooks::token($this->connection));

        return $this->call('POST', $url, [], [], [], ['HTTP_STRIPE_SIGNATURE' => "t=$time,v1=$signature", 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $payload);
    }

    protected function saveSecret(): void
    {
        $this->putJson("/api/integrations/{$this->connection->id}/webhook-secret", ['secret' => self::SECRET], $this->h)->assertOk();
    }

    protected function customerEvent(string $type = 'customer.created', array $over = []): array
    {
        return ['type' => $type, 'data' => ['object' => $over + ['id' => 'cus_1', 'email' => 'Ann@Example.com', 'name' => 'Ann Lee', 'phone' => '+61400111222']]];
    }

    protected function paymentEvent(array $over = []): array
    {
        return ['type' => 'payment_intent.succeeded', 'data' => ['object' => $over + ['id' => 'pi_1', 'customer' => 'cus_1', 'amount' => 4900, 'amount_received' => 4900, 'currency' => 'aud', 'created' => time(), 'receipt_email' => null]]];
    }

    // ------------------------------------------------------------------ the connection and its address

    public function test_the_connection_says_where_stripe_should_send_events_and_whether_it_is_ready(): void
    {
        $row = collect($this->getJson('/api/integrations', $this->h)->json())->firstWhere('id', $this->connection->id);
        $this->assertSame('http://app.test/api/hooks/stripe/'.$this->connection->id.'/'.StripeWebhooks::token($this->connection), $row['webhook_url']);
        $this->assertFalse($row['webhook_ready']);

        $this->saveSecret();
        $row = collect($this->getJson('/api/integrations', $this->h)->json())->firstWhere('id', $this->connection->id);
        $this->assertTrue($row['webhook_ready']);
        $this->assertStringNotContainsString(self::SECRET, json_encode($row)); // the secret is never given back

        $providers = collect($this->getJson('/api/integrations/providers', $this->h)->json())->keyBy('key');
        $this->assertSame(['customer.created', 'customer.updated', 'payment_intent.succeeded'], $providers['stripe']['webhooks']['events']);
        $this->assertNull($providers['mailchimp']['webhooks']); // only platforms that can send them
    }

    public function test_only_something_shaped_like_a_signing_secret_is_accepted(): void
    {
        $this->putJson("/api/integrations/{$this->connection->id}/webhook-secret", ['secret' => 'not-a-secret'], $this->h)->assertStatus(422);
        $this->putJson("/api/integrations/{$this->connection->id}/webhook-secret", [], $this->h)->assertStatus(422);
    }

    // ------------------------------------------------------------------ proof that the message is Stripe's

    public function test_a_message_with_a_wrong_stale_or_missing_signature_is_refused(): void
    {
        $this->saveSecret();

        $this->event($this->customerEvent(), secret: 'whsec_somebody_else_entirely')->assertStatus(400);
        $this->event($this->customerEvent(), time: time() - 3600)->assertStatus(400); // a copy kept and replayed later
        $this->call('POST', '/api/hooks/stripe/'.$this->connection->id.'/'.StripeWebhooks::token($this->connection), [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($this->customerEvent()))->assertStatus(400);
        $this->assertSame(0, Person::withoutGlobalScopes()->count());
    }

    public function test_the_address_cannot_be_guessed_and_an_unsaved_secret_is_not_a_way_in(): void
    {
        $this->event($this->customerEvent(), token: 'guess')->assertNotFound();
        $this->call('POST', '/api/hooks/stripe/9999/'.StripeWebhooks::token($this->connection), [], [], [], [], '{}')->assertNotFound();
        $this->event($this->customerEvent())->assertStatus(400); // no secret saved yet: nothing can be proven, so nothing is accepted
    }

    // ------------------------------------------------------------------ customers

    public function test_a_new_stripe_customer_becomes_a_person_at_once(): void
    {
        $this->saveSecret();

        $this->event($this->customerEvent())->assertOk()->assertJsonPath('handled', 'customer');

        $ann = Person::withoutGlobalScopes()->where('email', 'ann@example.com')->sole();
        $this->assertSame(['Ann', 'Lee', 'stripe'], [$ann->first_name, $ann->last_name, $ann->source]);
        $this->assertFalse($ann->is_subscribed); // payment is not permission to market
        $this->assertSame('cus_1', PersonSource::withoutGlobalScope('company')->where('person_id', $ann->id)->where('platform', 'stripe')->value('external_id'));
        $this->assertNotNull(Integration::withoutGlobalScopes()->sole()->settings['last_webhook_at']);
    }

    public function test_a_changed_customer_is_completed_never_duplicated_or_overwritten(): void
    {
        $this->saveSecret();
        $this->event($this->customerEvent())->assertOk();

        $this->event($this->customerEvent('customer.updated', ['name' => 'Someone Else', 'phone' => '+61999000111']))->assertOk();

        $this->assertSame(1, Person::withoutGlobalScopes()->count());
        $ann = Person::withoutGlobalScopes()->sole();
        $this->assertSame(['Ann', '+61400111222'], [$ann->first_name, $ann->phone]); // what we already knew stays
    }

    // ------------------------------------------------------------------ purchases and the workflows they start

    protected function workflow(string $trigger): Workflow
    {
        $workflow = (new Workflow())->forceFill([
            'company_id' => $this->connection->company_id, 'name' => $trigger, 'status' => 'ACTIVE', 'trigger_type' => $trigger, 'trigger_config' => [],
            'steps' => [['type' => 'add_tag', 'config' => ['tag_id' => 0]]],
        ]);
        $workflow->save();

        return $workflow;
    }

    public function test_a_payment_records_a_purchase_and_starts_the_purchase_workflows_and_the_first_purchase_one(): void
    {
        $this->saveSecret();
        $any = $this->workflow('purchase_made');
        $first = $this->workflow('first_purchase');
        $this->event($this->customerEvent())->assertOk();

        $this->event($this->paymentEvent())->assertOk()->assertJsonPath('handled', 'purchase');

        $purchase = PersonPurchase::withoutGlobalScope('company')->sole();
        $this->assertSame([4900, 'AUD', 'stripe', 'pi_1'], [$purchase->amount, $purchase->currency, $purchase->platform, $purchase->external_id]);
        $this->assertSame(1, WorkflowRun::withoutGlobalScope('company')->where('workflow_id', $any->id)->count());
        $this->assertSame(1, WorkflowRun::withoutGlobalScope('company')->where('workflow_id', $first->id)->count());
    }

    public function test_a_second_purchase_starts_only_the_every_purchase_workflow(): void
    {
        $this->saveSecret();
        $any = $this->workflow('purchase_made');
        $first = $this->workflow('first_purchase');
        $this->event($this->customerEvent())->assertOk();
        $this->event($this->paymentEvent())->assertOk();
        WorkflowRun::withoutGlobalScope('company')->update(['status' => 'COMPLETED']); // the first runs are over, so the same person may start them again

        $this->event($this->paymentEvent(['id' => 'pi_2', 'amount_received' => 1500]))->assertOk();

        $this->assertSame(2, PersonPurchase::withoutGlobalScope('company')->count());
        $this->assertSame(2, WorkflowRun::withoutGlobalScope('company')->where('workflow_id', $any->id)->count());
        $this->assertSame(1, WorkflowRun::withoutGlobalScope('company')->where('workflow_id', $first->id)->count()); // not their first any more
    }

    public function test_a_payment_sent_again_by_stripe_changes_nothing(): void
    {
        $this->saveSecret();
        $any = $this->workflow('purchase_made');
        $this->event($this->customerEvent())->assertOk();
        $this->event($this->paymentEvent())->assertOk();

        $this->event($this->paymentEvent())->assertOk()->assertJsonPath('handled', 'duplicate'); // Stripe retries when it is not sure

        $this->assertSame(1, PersonPurchase::withoutGlobalScope('company')->count());
        $this->assertSame(1, WorkflowRun::withoutGlobalScope('company')->where('workflow_id', $any->id)->count());
    }

    public function test_a_payment_from_a_customer_not_met_yet_asks_stripe_who_they_are(): void
    {
        $this->saveSecret();
        Http::swap(new Factory());
        Http::fake(['*/v1/customers/cus_77' => Http::response(['id' => 'cus_77', 'email' => 'new@example.com', 'name' => 'Nia New', 'phone' => null])]);

        $this->event($this->paymentEvent(['id' => 'pi_77', 'customer' => 'cus_77']))->assertOk()->assertJsonPath('handled', 'purchase');

        $nia = Person::withoutGlobalScopes()->where('email', 'new@example.com')->sole();
        $this->assertSame($nia->id, PersonPurchase::withoutGlobalScope('company')->sole()->person_id);
    }

    public function test_a_payment_nobody_can_be_found_for_and_other_events_are_acknowledged_and_ignored(): void
    {
        $this->saveSecret();
        Http::swap(new Factory());
        Http::fake(fn () => Http::response([], 404)); // Stripe does not know the customer either

        $this->event($this->paymentEvent(['customer' => 'cus_ghost']))->assertOk()->assertJsonPath('handled', 'ignored');
        $this->event(['type' => 'invoice.paid', 'data' => ['object' => ['id' => 'in_1']]])->assertOk()->assertJsonPath('handled', 'ignored'); // an event we do not use

        $this->assertSame(0, PersonPurchase::withoutGlobalScope('company')->count());
    }

    public function test_the_two_new_triggers_are_in_the_catalogue(): void
    {
        $list = collect($this->getJson('/api/automation/triggers', $this->h)->assertOk()->json())->keyBy('type');

        $this->assertSame(['Purchases', 'Purchases'], [$list['purchase_made']['group'], $list['first_purchase']['group']]);
        $this->assertSame('Person makes their first purchase', $list['first_purchase']['label']);
    }
}
