<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** How long a sign-in lasts, how often things can be tried, and getting back in after forgetting a password. */
class SignInSecurityTest extends TestCase
{
    use RefreshDatabase;

    /** Every request is made as whoever its token says: the guard must not remember the person of the request before. */
    public function json($method, $uri, array $data = [], array $headers = [], $options = 0)
    {
        $this->app['auth']->forgetGuards();

        return parent::json($method, $uri, $data, $headers, $options);
    }

    protected function register(string $email = 'pat@acme.com'): array
    {
        $r = $this->postJson('/api/register', ['company_name' => 'Acme', 'name' => 'Pat', 'email' => $email, 'password' => 'password123', 'password_confirmation' => 'password123'])->assertOk();

        return ['Authorization' => 'Bearer '.$r->json('token'), 'Accept' => 'application/json'];
    }

    // ------------------------------------------------------------------ how long a sign-in lasts

    public function test_a_sign_in_expires_after_the_configured_days_and_the_person_must_sign_in_again(): void
    {
        config(['sanctum.login_days' => 7]);
        $h = $this->register();

        $token = PersonalAccessToken::latest('id')->first();
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $token->expires_at->timestamp, 5);
        $this->getJson('/api/me', $h)->assertOk();

        $this->travel(8)->days();
        $this->getJson('/api/me', $h)->assertUnauthorized(); // expired: the app sends the person to the sign-in page
    }

    public function test_an_api_key_does_not_expire_with_the_sign_in(): void
    {
        $h = $this->register();
        $key = $this->postJson('/api/api-keys', ['name' => 'Zapier'], $h)->assertCreated()->json('key');

        $this->assertNull(PersonalAccessToken::where('name', 'api:Zapier')->value('expires_at')); // meant to last until it is deleted

        $this->travel(400)->days();
        $this->getJson('/api/v1/people?email=nobody@x.com', ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json'])->assertStatus(404);
    }

    public function test_expired_sign_ins_are_cleaned_up(): void
    {
        $this->register();
        $this->travel(40)->days();

        $this->artisan('sanctum:prune-expired', ['--hours' => 24])->assertSuccessful();
        $this->assertSame(0, PersonalAccessToken::count());
    }

    // ------------------------------------------------------------------ how often things can be tried

    public function test_a_password_cannot_be_guessed_by_trying_over_and_over(): void
    {
        $this->register('pat@acme.com');
        $this->register('sam@other.com');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'pat@acme.com', 'password' => 'wrong'])->assertStatus(422);
        }
        $this->postJson('/api/login', ['email' => 'pat@acme.com', 'password' => 'password123'])->assertStatus(429); // even the right password waits
        $this->postJson('/api/login', ['email' => 'sam@other.com', 'password' => 'password123'])->assertOk(); // somebody else's sign-in is not held up
    }

    public function test_the_dashboard_api_has_a_limit_for_each_signed_in_person(): void
    {
        config(['app.api_rate_limit' => 3]);
        $pat = $this->register('pat@acme.com');
        $sam = $this->register('sam@other.com');

        for ($i = 0; $i < 3; $i++) {
            $this->getJson('/api/tags', $pat)->assertOk();
        }
        $this->getJson('/api/tags', $pat)->assertStatus(429);
        $this->getJson('/api/tags', $sam)->assertOk(); // the limit is per person
    }

    public function test_exports_have_a_lower_limit_than_ordinary_requests(): void
    {
        $h = $this->register();

        for ($i = 0; $i < 20; $i++) {
            $this->get('/api/people/export', $h)->assertOk();
        }
        $this->get('/api/people/export', $h)->assertStatus(429);
        $this->getJson('/api/people', $h)->assertOk(); // everything else is unaffected
    }

    // ------------------------------------------------------------------ forgot password

    public function test_a_reset_link_is_emailed_and_opens_the_apps_own_page(): void
    {
        config(['services.mail_oauth.frontend_url' => 'http://front.test']);
        Notification::fake();
        $this->register('pat@acme.com');
        $user = User::where('email', 'pat@acme.com')->firstOrFail();

        $this->postJson('/api/forgot-password', ['email' => 'pat@acme.com'])->assertOk();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use ($user) {
            $url = $n->toMail($user)->actionUrl;

            return str_starts_with($url, 'http://front.test/reset-password?token=') && str_contains($url, 'email=pat%40acme.com');
        });
    }

    public function test_the_answer_never_says_whether_an_address_has_an_account(): void
    {
        Notification::fake();
        $this->register('pat@acme.com');

        $known = $this->postJson('/api/forgot-password', ['email' => 'pat@acme.com'])->assertOk()->json();
        $unknown = $this->postJson('/api/forgot-password', ['email' => 'nobody@acme.com'])->assertOk()->json();

        $this->assertSame($known, $unknown);
        Notification::assertSentToTimes(User::where('email', 'pat@acme.com')->first(), ResetPassword::class, 1);
        Notification::assertCount(1); // and nothing went to the address that has no account
    }

    public function test_a_new_password_is_chosen_with_the_link_and_signs_the_person_out_everywhere(): void
    {
        $old = $this->register('pat@acme.com');
        $user = User::where('email', 'pat@acme.com')->firstOrFail();
        $token = Password::createToken($user);

        $this->postJson('/api/reset-password', ['token' => $token, 'email' => 'pat@acme.com', 'password' => 'a-brand-new-one', 'password_confirmation' => 'a-brand-new-one'])->assertOk();

        $this->getJson('/api/me', $old)->assertUnauthorized(); // the old sign-in no longer works
        $this->postJson('/api/login', ['email' => 'pat@acme.com', 'password' => 'password123'])->assertStatus(422);
        $this->postJson('/api/login', ['email' => 'pat@acme.com', 'password' => 'a-brand-new-one'])->assertOk();
        $this->assertDatabaseHas('activity_logs', ['user_id' => $user->id, 'action' => 'password_reset']);
    }

    public function test_a_link_works_once_and_a_wrong_one_does_not_work_at_all(): void
    {
        $this->register('pat@acme.com');
        $user = User::where('email', 'pat@acme.com')->firstOrFail();
        $token = Password::createToken($user);
        $body = fn (string $t, string $pw) => ['token' => $t, 'email' => 'pat@acme.com', 'password' => $pw, 'password_confirmation' => $pw];

        $this->postJson('/api/reset-password', $body('not-the-token', 'whatever-123'))->assertStatus(422)->assertJsonPath('errors.email.0', 'This link is not valid any more. Ask for a new one.');
        $this->postJson('/api/reset-password', $body($token, 'first-new-pass'))->assertOk();
        $this->postJson('/api/reset-password', $body($token, 'second-new-pass'))->assertStatus(422); // already used
        $this->postJson('/api/reset-password', ['token' => 'x', 'email' => 'pat@acme.com', 'password' => 'short', 'password_confirmation' => 'short'])->assertStatus(422); // too short
    }

    public function test_asking_for_links_is_limited(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/forgot-password', ['email' => "x$i@acme.com"])->assertOk();
        }
        $this->postJson('/api/forgot-password', ['email' => 'x9@acme.com'])->assertStatus(429);
    }
}
