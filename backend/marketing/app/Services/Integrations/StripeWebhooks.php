<?php

namespace App\Services\Integrations;

use App\Models\Integration;
use App\Models\Person;
use App\Models\PersonPurchase;
use App\Models\PersonSource;
use App\Services\Automation;

/**
 * What Stripe tells us the moment something happens, instead of waiting for the next sync:
 *  - a customer is created or changed: the person is added or completed, exactly as a sync would (same rules, same history);
 *  - a payment succeeds: the purchase is recorded once (a retried webhook changes nothing) and the "makes a purchase" workflows start,
 *    and the "makes their first purchase" ones when it is the first.
 * Everything else Stripe sends is acknowledged and ignored.
 */
class StripeWebhooks
{
    /** The events to switch on for the endpoint in Stripe. */
    public const EVENTS = ['customer.created', 'customer.updated', 'payment_intent.succeeded'];

    /** How old a signed message may be (seconds): a copy kept and replayed later is refused. */
    protected const TOLERANCE = 300;

    public function __construct(protected Integration $integration)
    {
    }

    /** The secret part of the connection's webhook address, so the address cannot be guessed from the connection's number. */
    public static function token(Integration $integration): string
    {
        return substr(hash_hmac('sha256', 'stripe-webhook|'.$integration->id, (string) config('app.key')), 0, 40);
    }

    public static function url(Integration $integration): string
    {
        return rtrim((string) config('app.url'), '/').'/api/hooks/stripe/'.$integration->id.'/'.self::token($integration);
    }

    /**
     * Is the message really from Stripe? Its header carries a time and a signature made with the endpoint's signing secret over "time.body".
     */
    public static function verify(string $payload, ?string $header, string $secret, ?int $now = null): bool
    {
        $time = null;
        $signatures = [];
        foreach (explode(',', (string) $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $key === 't' && $time = (int) $value;
            $key === 'v1' && $signatures[] = $value;
        }
        if (! $time || ! $signatures || abs(($now ?? time()) - $time) > self::TOLERANCE) {
            return false;
        }
        $expected = hash_hmac('sha256', $time.'.'.$payload, $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /** @return string what was done, for the answer and the tests */
    public function handle(array $event): string
    {
        $object = (array) ($event['data']['object'] ?? []);

        return match ($event['type'] ?? '') {
            'customer.created', 'customer.updated' => $this->customer($object) ? 'customer' : 'ignored',
            'payment_intent.succeeded' => $this->payment($object),
            default => 'ignored',
        };
    }

    protected function provider(): StripeProvider
    {
        $provider = Providers::find('stripe');
        assert($provider instanceof StripeProvider);

        return $provider;
    }

    /** The person for a Stripe customer, added or completed by the same importer a sync uses. */
    protected function customer(array $stripeCustomer): ?Person
    {
        $row = $this->provider()->fromStripe($stripeCustomer);
        $stats = ['fetched' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0];
        (new Importer($this->integration))->import([$row], $stats);

        return $this->personByCustomer((string) ($stripeCustomer['id'] ?? ''), $row['email']);
    }

    protected function personByCustomer(string $customerId, ?string $email): ?Person
    {
        $companyId = $this->integration->company_id;
        if ($customerId !== '') {
            $source = PersonSource::withoutGlobalScope('company')->where('company_id', $companyId)->where('platform', 'stripe')
                ->where('integration_id', $this->integration->id)->where('external_id', $customerId)->first();
            if ($source && ($person = Person::withoutGlobalScope('company')->find($source->person_id))) {
                return $person;
            }
        }

        return $email ? Person::withoutGlobalScope('company')->where('company_id', $companyId)->where('email', $email)->first() : null;
    }

    /** A successful payment: record it once, and start the workflows that listen for purchases. */
    protected function payment(array $payment): string
    {
        $id = (string) ($payment['id'] ?? '');
        $customerId = (string) ($payment['customer'] ?? '');
        $email = filled($payment['receipt_email'] ?? null) ? mb_strtolower((string) $payment['receipt_email']) : null;

        $person = $this->personByCustomer($customerId, $email);
        if (! $person && $customerId !== '') { // a customer we have not met yet: ask Stripe who they are
            try {
                $person = $this->customer($this->provider()->customerById($this->integration, $customerId));
            } catch (IntegrationException) {
                $person = null;
            }
        }
        if ($id === '' || ! $person) {
            return 'ignored'; // nobody to attach it to
        }

        $purchase = PersonPurchase::withoutGlobalScope('company')->firstOrCreate(
            ['integration_id' => $this->integration->id, 'external_id' => $id],
            [
                'company_id' => $this->integration->company_id, 'person_id' => $person->id, 'platform' => 'stripe',
                'amount' => (int) ($payment['amount_received'] ?? $payment['amount'] ?? 0), 'currency' => isset($payment['currency']) ? strtoupper(substr((string) $payment['currency'], 0, 3)) : null,
                'purchased_at' => isset($payment['created']) ? now()->setTimestamp((int) $payment['created']) : now(),
            ],
        );
        if (! $purchase->wasRecentlyCreated) {
            return 'duplicate'; // Stripe sends events again when it is not sure they arrived
        }

        $context = ['amount' => $purchase->amount, 'currency' => $purchase->currency];
        Automation::fire('purchase_made', $person, $context);
        if (PersonPurchase::withoutGlobalScope('company')->where('person_id', $person->id)->count() === 1) {
            Automation::fire('first_purchase', $person, $context);
        }

        return 'purchase';
    }
}
