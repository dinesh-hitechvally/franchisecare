<?php

namespace App\Http\Controllers;

use App\Models\Integration;
use App\Services\Integrations\StripeWebhooks;
use Illuminate\Http\Request;

/** What platforms send us the moment something happens (Stripe, for now). Public: the signature on each message is the proof it is genuine. */
class IntegrationWebhookController extends Controller
{
    public function stripe(Request $request, int $integration, string $token)
    {
        $connection = Integration::withoutGlobalScope('company')->where('provider', 'stripe')->find($integration);
        // an address that does not match (a guess, or a connection that was removed) is simply not found
        abort_unless($connection && hash_equals(StripeWebhooks::token($connection), $token), 404);

        $secret = (string) (($connection->secrets ?? [])['webhook_secret'] ?? '');
        abort_if($secret === '', 400, 'The signing secret for this webhook has not been saved yet.');
        abort_unless(StripeWebhooks::verify($request->getContent(), $request->header('Stripe-Signature'), $secret), 400, 'The signature does not match.');

        $outcome = (new StripeWebhooks($connection))->handle((array) json_decode($request->getContent(), true));
        $connection->forceFill(['settings' => array_merge($connection->settings ?? [], ['last_webhook_at' => now()->toIso8601String()])])->save();

        return ['received' => true, 'handled' => $outcome];
    }
}
