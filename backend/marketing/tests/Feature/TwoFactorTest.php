<?php

namespace Tests\Feature;

use App\Enums\TwoFactorType;
use App\Models\TwoFactorMethod;
use App\Models\User;
use App\Services\Sms\SmsDriver;
use App\Services\Sms\SmsManager;
use App\Services\TwoFactor\Totp;
use App\Services\TwoFactor\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** A second step after the password: authenticator app, email code, SMS code, and recovery codes. */
class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected array $h;

    /** The texts "sent" so far, as [number, text]. */
    public array $texts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/register', ['company_name' => 'Acme', 'name' => 'Olive', 'email' => 'o@acme.com', 'password' => 'password123', 'password_confirmation' => 'password123'])->assertOk()->json('token');
        $this->h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];

        $test = $this;
        $driver = new class ($test) implements SmsDriver {
            public function __construct(protected TwoFactorTest $test)
            {
            }

            public function send(string $to, string $body): string
            {
                $this->test->texts[] = [$to, $body];

                return 'x';
            }
        };
        $this->app->instance(SmsManager::class, new class ($driver) extends SmsManager {
            public function __construct(protected SmsDriver $driver)
            {
            }

            public function forCompany($company): SmsDriver
            {
                return $this->driver;
            }
        });
    }

    /** The six-digit code in the last email sent. */
    protected function emailedCode(): string
    {
        $message = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        preg_match('/code is (\d{6})/', (string) $message->getHtmlBody(), $m);

        return $m[1] ?? $this->fail('No code was emailed.');
    }

    protected function textedCode(): string
    {
        preg_match('/code is (\d{6})/', end($this->texts)[1] ?? '', $m);

        return $m[1] ?? $this->fail('No code was texted.');
    }

    /** Sets up an authenticator app and returns [secret, recovery codes]. */
    protected function setUpApp(): array
    {
        $secret = $this->postJson('/api/two-factor/totp/start', [], $this->h)->assertOk()->json('secret');
        $done = $this->postJson('/api/two-factor/totp/confirm', ['code' => Totp::code($secret, Totp::step())], $this->h)->assertOk();

        return [$secret, $done->json('recovery_codes')];
    }

    protected function signIn(string $email = 'o@acme.com')
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/login', ['email' => $email, 'password' => 'password123']);
    }

    protected function verify(string $challenge, string $method, string $code)
    {
        return $this->postJson('/api/two-factor/challenge/verify', ['challenge' => $challenge, 'method' => $method, 'code' => $code]);
    }

    // ------------------------------------------------------------------ the codes themselves

    public function test_the_totp_codes_match_the_published_test_vector_and_the_clock_drift_is_tolerated(): void
    {
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // "12345678901234567890", RFC 6238
        $this->assertSame('287082', Totp::code($secret, intdiv(59, 30)));
        $this->assertSame('081804', Totp::code($secret, intdiv(1111111109, 30)));

        $this->assertSame(intdiv(1000, 30), Totp::verify($secret, Totp::code($secret, intdiv(1000, 30)), null, 1000));
        $this->assertNotNull(Totp::verify($secret, Totp::code($secret, intdiv(1000, 30) - 1), null, 1000)); // a slow clock
        $this->assertNull(Totp::verify($secret, Totp::code($secret, intdiv(1000, 30) - 3), null, 1000));   // too old
        $this->assertNull(Totp::verify($secret, 'abcdef', null, 1000));
        $this->assertNull(Totp::verify($secret, Totp::code($secret, 40), 40, 1200)); // already used
    }

    // ------------------------------------------------------------------ setting up

    public function test_nothing_is_on_until_the_first_code_is_proven(): void
    {
        $this->getJson('/api/two-factor', $this->h)->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('available.SMS', true);

        $start = $this->postJson('/api/two-factor/totp/start', [], $this->h)->assertOk();
        $this->assertStringStartsWith('otpauth://totp/', $start->json('uri'));
        $this->assertStringContainsString('secret='.$start->json('secret'), $start->json('uri'));
        $this->signIn()->assertOk()->assertJsonStructure(['token']); // started is not enabled

        $this->postJson('/api/two-factor/totp/confirm', ['code' => '000000'], $this->h)->assertStatus(422);
        $this->getJson('/api/two-factor', $this->h)->assertJsonPath('enabled', false);
    }

    public function test_the_first_way_gives_recovery_codes_once_and_later_ways_do_not(): void
    {
        [$secret, $codes] = $this->setUpApp();
        $this->assertCount(8, $codes);
        $this->getJson('/api/two-factor', $this->h)->assertJsonPath('enabled', true)->assertJsonPath('methods.0.type', 'TOTP')->assertJsonPath('recovery_codes_left', 8);
        $this->assertStringNotContainsString($secret, $this->getJson('/api/two-factor', $this->h)->getContent()); // the secret is never given back
        $this->assertDatabaseMissing('two_factor_recovery_codes', ['code_hash' => $codes[0]]);                  // only hashes are kept

        $this->postJson('/api/two-factor/email/start', [], $this->h)->assertStatus(422); // an app and a sent code do not mix
    }

    public function test_email_and_text_message_can_be_used_together_and_the_second_gives_no_new_recovery_codes(): void
    {
        $this->postJson('/api/two-factor/email/start', [], $this->h)->assertOk();
        $first = $this->postJson('/api/two-factor/email/confirm', ['code' => $this->emailedCode()], $this->h)->assertOk();
        $this->assertCount(8, $first->json('recovery_codes'));

        $this->postJson('/api/two-factor/sms/start', ['phone' => '+61412345678'], $this->h)->assertOk();
        $this->postJson('/api/two-factor/sms/confirm', ['code' => $this->textedCode()], $this->h)->assertOk()->assertJsonPath('recovery_codes', null)->assertJsonCount(2, 'methods');
    }

    public function test_an_authenticator_app_and_email_or_text_do_not_mix_either_way_round(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class); // the rate limits have their own test
        // an app first: no email, no text
        $this->setUpApp();
        $this->postJson('/api/two-factor/email/start', [], $this->h)->assertStatus(422)->assertJsonValidationErrors('type');
        $this->postJson('/api/two-factor/sms/start', ['phone' => '+61412345678'], $this->h)->assertStatus(422)->assertJsonValidationErrors('type');
        $this->assertSame([], $this->texts);

        // removed, then email first: no app
        $this->deleteJson('/api/two-factor/totp', ['password' => 'password123'], $this->h)->assertOk();
        $this->postJson('/api/two-factor/email/start', [], $this->h)->assertOk();
        $this->postJson('/api/two-factor/email/confirm', ['code' => $this->emailedCode()], $this->h)->assertOk();
        $this->postJson('/api/two-factor/totp/start', [], $this->h)->assertStatus(422)->assertJsonValidationErrors('type');
        $this->getJson('/api/two-factor', $this->h)->assertJsonCount(1, 'methods')->assertJsonPath('methods.0.type', 'EMAIL');

        // after removing the email way the app can be chosen
        $this->deleteJson('/api/two-factor/email', ['password' => 'password123'], $this->h)->assertOk();
        $this->postJson('/api/two-factor/totp/start', [], $this->h)->assertOk();
    }

    public function test_the_secret_is_stored_encrypted(): void
    {
        $secret = $this->postJson('/api/two-factor/totp/start', [], $this->h)->json('secret');
        $this->assertStringNotContainsString($secret, (string) DB::table('two_factor_methods')->value('secret'));
    }

    // ------------------------------------------------------------------ signing in

    public function test_with_an_authenticator_app_the_password_alone_gets_no_session(): void
    {
        [$secret] = $this->setUpApp();

        $r = $this->signIn()->assertOk()->assertJsonPath('two_factor', true)->assertJsonPath('methods.0.type', 'TOTP');
        $this->assertArrayNotHasKey('token', $r->json());
        $this->assertArrayNotHasKey('user', $r->json());

        $next = Totp::code($secret, Totp::step() + 1); // the code used while setting up cannot be used again, so take the next one
        $ok = $this->verify($r->json('challenge'), 'TOTP', $next)->assertOk();
        $this->assertNotEmpty($ok->json('token'));
        $this->assertSame('OWNER', $ok->json('user.role'));
        $this->getJson('/api/me', ['Authorization' => 'Bearer '.$ok->json('token'), 'Accept' => 'application/json'])->assertOk()->assertJsonPath('user.two_factor', true);
    }

    public function test_a_code_that_was_used_cannot_be_used_again(): void
    {
        [$secret] = $this->setUpApp(); // the confirming code is used up
        $challenge = $this->signIn()->json('challenge');

        $this->verify($challenge, 'TOTP', Totp::code($secret, Totp::step()))->assertStatus(422);
    }

    public function test_an_unknown_challenge_is_refused(): void
    {
        $this->verify('nope', 'TOTP', '123456')->assertStatus(422)->assertJsonValidationErrors('challenge');
    }

    public function test_enough_wrong_codes_end_the_challenge(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class); // the rate limiter has its own test below
        $this->setUpApp();
        $challenge = $this->signIn()->json('challenge');

        foreach (range(1, 10) as $i) {
            $this->verify($challenge, 'RECOVERY', 'aaaaa-bbbbb')->assertStatus(422)->assertJsonValidationErrors('code');
        }

        $this->verify($challenge, 'RECOVERY', 'aaaaa-bbbbb')->assertJsonValidationErrors('challenge'); // the password has to be entered again
    }

    public function test_an_emailed_code_signs_in_once(): void
    {
        $this->postJson('/api/two-factor/email/start', [], $this->h)->assertOk();
        $this->postJson('/api/two-factor/email/confirm', ['code' => $this->emailedCode()], $this->h)->assertOk();

        $r = $this->signIn()->assertJsonPath('two_factor', true)->assertJsonPath('methods.0.hint', 'o***@acme.com');
        $this->postJson('/api/two-factor/challenge/send', ['challenge' => $r->json('challenge'), 'method' => 'EMAIL'])->assertOk();
        $code = $this->emailedCode();

        $this->verify($r->json('challenge'), 'EMAIL', $code === '111111' ? '222222' : '111111')->assertStatus(422);
        $this->verify($r->json('challenge'), 'EMAIL', $code)->assertOk()->assertJsonStructure(['token']);
        $this->verify($r->json('challenge'), 'EMAIL', $code)->assertStatus(422); // used
    }

    public function test_a_texted_code_needs_a_proper_number_and_signs_in(): void
    {
        $this->postJson('/api/two-factor/sms/start', ['phone' => '0412345678'], $this->h)->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->postJson('/api/two-factor/sms/start', ['phone' => '+61412345678'], $this->h)->assertOk();
        $this->assertSame('+61412345678', $this->texts[0][0]);
        $this->postJson('/api/two-factor/sms/confirm', ['code' => $this->textedCode()], $this->h)->assertOk();

        $r = $this->signIn()->assertJsonPath('methods.0.type', 'SMS')->assertJsonPath('methods.0.hint', '••• 5678');
        $this->postJson('/api/two-factor/challenge/send', ['challenge' => $r->json('challenge'), 'method' => 'SMS'])->assertOk();
        $this->verify($r->json('challenge'), 'SMS', $this->textedCode())->assertOk()->assertJsonStructure(['token']);
    }

    public function test_a_way_that_is_not_set_up_cannot_be_asked_for_a_code(): void
    {
        $this->setUpApp();
        $challenge = $this->signIn()->json('challenge');

        $this->postJson('/api/two-factor/challenge/send', ['challenge' => $challenge, 'method' => 'SMS'])->assertStatus(422);
        $this->assertSame([], $this->texts);
    }

    public function test_a_recovery_code_works_once(): void
    {
        [, $codes] = $this->setUpApp();

        $this->verify($this->signIn()->json('challenge'), 'RECOVERY', strtoupper($codes[0]))->assertOk()->assertJsonStructure(['token']);
        $this->verify($this->signIn()->json('challenge'), 'RECOVERY', $codes[0])->assertStatus(422);
        $this->getJson('/api/two-factor', $this->h)->assertJsonPath('recovery_codes_left', 7);
    }

    // ------------------------------------------------------------------ changing and removing

    public function test_removing_a_way_or_making_new_codes_needs_the_password(): void
    {
        [, $codes] = $this->setUpApp();

        $this->deleteJson('/api/two-factor/totp', [], $this->h)->assertStatus(422);
        $this->deleteJson('/api/two-factor/totp', ['password' => 'wrong-password'], $this->h)->assertStatus(422);
        $this->postJson('/api/two-factor/recovery-codes', ['password' => 'wrong-password'], $this->h)->assertStatus(422);
        $this->getJson('/api/two-factor', $this->h)->assertJsonPath('enabled', true);

        $new = $this->postJson('/api/two-factor/recovery-codes', ['password' => 'password123'], $this->h)->assertOk()->json('recovery_codes');
        $this->assertNotSame($codes, $new);
        $this->verify($this->signIn()->json('challenge'), 'RECOVERY', $codes[0])->assertStatus(422); // the old ones are gone

        $this->deleteJson('/api/two-factor/totp', ['password' => 'password123'], $this->h)->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('recovery_codes_left', 0);
        $this->signIn()->assertOk()->assertJsonStructure(['token']);
    }

    public function test_removing_one_of_several_ways_keeps_the_rest(): void
    {
        $this->setUpEmailAndSms();

        $this->deleteJson('/api/two-factor/sms', ['password' => 'password123'], $this->h)->assertOk()->assertJsonPath('enabled', true)->assertJsonCount(1, 'methods');
        $this->assertSame(8, $this->getJson('/api/two-factor', $this->h)->json('recovery_codes_left'));
    }

    public function test_a_viewer_can_still_protect_their_own_sign_in(): void
    {
        $this->postJson('/api/users', ['name' => 'Vic', 'email' => 'vic@acme.com', 'password' => 'password123', 'role' => 'VIEWER'], $this->h)->assertCreated();
        $v = ['Authorization' => 'Bearer '.$this->signIn('vic@acme.com')->json('token'), 'Accept' => 'application/json'];

        $this->postJson('/api/two-factor/totp/start', [], $v)->assertOk();
        $this->postJson('/api/people', ['email' => 'x@y.com'], $v)->assertForbidden(); // still read-only elsewhere
    }

    // ------------------------------------------------------------------ an admin helping

    public function test_an_admin_can_reset_a_colleague_who_is_locked_out_but_not_the_owner(): void
    {
        $this->postJson('/api/users', ['name' => 'Ada', 'email' => 'ada@acme.com', 'password' => 'password123', 'role' => 'ADMIN'], $this->h)->assertCreated();
        $this->postJson('/api/users', ['name' => 'Ed', 'email' => 'ed@acme.com', 'password' => 'password123', 'role' => 'EDITOR'], $this->h)->assertCreated();
        $ada = User::where('email', 'ada@acme.com')->first();
        $ed = User::where('email', 'ed@acme.com')->first();
        $owner = User::where('email', 'o@acme.com')->first();
        (new TwoFactorMethod())->forceFill(['user_id' => $ed->id, 'type' => TwoFactorType::Email, 'confirmed_at' => now()])->save();
        (new TwoFactorMethod())->forceFill(['user_id' => $owner->id, 'type' => TwoFactorType::Email, 'confirmed_at' => now()])->save();
        $edToken = $this->postJson('/api/login', ['email' => 'ada@acme.com', 'password' => 'password123'])->json('token'); // Ada has no second step
        $a = ['Authorization' => 'Bearer '.$edToken, 'Accept' => 'application/json'];

        $this->app['auth']->forgetGuards();
        $this->deleteJson("/api/users/{$owner->id}/two-factor", [], $a)->assertForbidden();
        $this->deleteJson("/api/users/{$ada->id}/two-factor", [], $a)->assertStatus(422); // not for oneself
        $this->app['auth']->forgetGuards();
        $this->deleteJson("/api/users/{$ed->id}/two-factor", [], $a)->assertNoContent();
        $this->assertSame(0, TwoFactorMethod::where('user_id', $ed->id)->count());
        $this->assertSame(1, TwoFactorMethod::where('user_id', $owner->id)->count());

        $this->signIn('ed@acme.com')->assertOk()->assertJsonStructure(['token']); // Ed is let in with the password again
        $editor = ['Authorization' => 'Bearer '.$this->signIn('ed@acme.com')->json('token'), 'Accept' => 'application/json'];
        $this->app['auth']->forgetGuards();
        $this->deleteJson("/api/users/{$ada->id}/two-factor", [], $editor)->assertForbidden(); // editors cannot reset anyone
    }

    public function test_trying_codes_is_rate_limited(): void
    {
        $this->setUpApp();
        $challenge = $this->signIn()->json('challenge');

        $statuses = [];
        foreach (range(1, 11) as $i) {
            $statuses[] = $this->verify($challenge, 'TOTP', '000000')->status();
        }

        $this->assertSame(429, end($statuses));
    }

    // ------------------------------------------------------------------ how often a code is asked for

    protected function frequency(string $value, string $password = 'password123')
    {
        return $this->putJson('/api/two-factor/settings', ['frequency' => $value, 'password' => $password], $this->h);
    }

    /** Signs in with a code and asks to trust the browser; returns the device token (or null). */
    protected function signInAndTrust(string $secret, int $offset = 1): ?string
    {
        $challenge = $this->signIn()->json('challenge');

        return $this->postJson('/api/two-factor/challenge/verify', ['challenge' => $challenge, 'method' => 'TOTP', 'code' => Totp::code($secret, Totp::step() + $offset), 'remember' => true])->assertOk()->json('device_token');
    }

    protected function signInWithDevice(?string $device, string $email = 'o@acme.com')
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/login', ['email' => $email, 'password' => 'password123', 'device' => $device]);
    }

    public function test_by_default_a_code_is_asked_for_every_sign_in_and_no_browser_is_trusted(): void
    {
        [$secret] = $this->setUpApp();
        $this->getJson('/api/two-factor', $this->h)->assertJsonPath('frequency', 'ALWAYS')->assertJsonCount(4, 'frequencies');

        $this->assertNull($this->signInAndTrust($secret));
        $this->signInWithDevice('anything')->assertJsonPath('two_factor', true)->assertJsonPath('trust_days', 0);
    }

    public function test_changing_how_often_needs_the_password_and_a_known_choice(): void
    {
        $this->setUpApp();
        $this->frequency('WEEKLY', 'wrong-password')->assertStatus(422);
        $this->frequency('YEARLY')->assertStatus(422);
        $this->frequency('WEEKLY')->assertOk()->assertJsonPath('frequency', 'WEEKLY');
        $this->assertSame('WEEKLY', User::first()->two_factor_frequency->value);
    }

    public function test_a_trusted_browser_skips_the_code_until_its_time_runs_out(): void
    {
        [$secret] = $this->setUpApp();
        $this->frequency('WEEKLY')->assertOk();
        $this->signIn()->assertJsonPath('trust_days', 7);

        $device = $this->signInAndTrust($secret);
        $this->assertNotEmpty($device);

        $this->travel(6)->days();
        $this->signInWithDevice($device)->assertOk()->assertJsonStructure(['token']); // inside the week
        $this->travel(2)->days();
        $this->signInWithDevice($device)->assertJsonPath('two_factor', true); // a week and a day after the code: asked again
    }

    public function test_a_browser_that_does_not_send_its_token_or_sends_the_wrong_one_is_asked(): void
    {
        [$secret] = $this->setUpApp();
        $this->frequency('MONTHLY')->assertOk();
        $device = $this->signInAndTrust($secret);

        $this->signInWithDevice(null)->assertJsonPath('two_factor', true);
        $this->signInWithDevice('not-the-token')->assertJsonPath('two_factor', true);
        $this->signInWithDevice($device)->assertJsonStructure(['token']);
    }

    public function test_a_trusted_browser_still_needs_the_password(): void
    {
        [$secret] = $this->setUpApp();
        $this->frequency('DAILY')->assertOk();
        $device = $this->signInAndTrust($secret);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['email' => 'o@acme.com', 'password' => 'wrong-password', 'device' => $device])->assertStatus(422)->assertJsonMissingPath('token');
    }

    public function test_one_persons_trusted_browser_does_not_work_for_another_person(): void
    {
        [$secret] = $this->setUpApp();
        $this->frequency('WEEKLY')->assertOk();
        $device = $this->signInAndTrust($secret);

        $this->postJson('/api/users', ['name' => 'Ed', 'email' => 'ed@acme.com', 'password' => 'password123', 'role' => 'EDITOR'], $this->h)->assertCreated();
        $ed = User::where('email', 'ed@acme.com')->first();
        (new TwoFactorMethod())->forceFill(['user_id' => $ed->id, 'type' => TwoFactorType::Email, 'confirmed_at' => now()])->save();
        $ed->forceFill(['two_factor_frequency' => 'WEEKLY'])->save();

        $this->signInWithDevice($device, 'ed@acme.com')->assertJsonPath('two_factor', true);
    }

    public function test_asking_every_time_again_stops_trusting_every_browser(): void
    {
        [$secret] = $this->setUpApp();
        $this->frequency('WEEKLY')->assertOk();
        $device = $this->signInAndTrust($secret);
        $this->getJson('/api/two-factor', $this->h)->assertJsonCount(1, 'devices');

        $this->frequency('ALWAYS')->assertOk()->assertJsonCount(0, 'devices');
        $this->frequency('WEEKLY')->assertOk();
        $this->signInWithDevice($device)->assertJsonPath('two_factor', true); // it was forgotten, not just paused
    }

    public function test_a_shorter_time_applies_to_browsers_already_trusted(): void
    {
        [$secret] = $this->setUpApp();
        $this->frequency('MONTHLY')->assertOk();
        $device = $this->signInAndTrust($secret);

        $this->travel(3)->days();
        $this->signInWithDevice($device)->assertJsonStructure(['token']);
        $this->frequency('DAILY')->assertOk();
        $this->signInWithDevice($device)->assertJsonPath('two_factor', true);
    }

    public function test_trusted_browsers_are_listed_by_name_and_can_be_removed(): void
    {
        [$secret, $codes] = $this->setUpApp();
        $this->frequency('WEEKLY')->assertOk();
        $device = $this->signInAndTrust($secret);
        $this->postJson('/api/two-factor/challenge/verify', ['challenge' => $this->signIn()->json('challenge'), 'method' => 'RECOVERY', 'code' => $codes[0], 'remember' => true])->assertOk(); // a second browser

        $list = $this->getJson('/api/two-factor', $this->h)->assertJsonCount(2, 'devices');
        $id = $list->json('devices.0.id');
        $this->assertNotNull($list->json('devices.0.expires_at'));
        $this->assertStringNotContainsString($device, $list->getContent()); // only a hash is kept

        $this->deleteJson("/api/two-factor/devices/$id", [], $this->h)->assertOk()->assertJsonCount(1, 'devices');
        $this->deleteJson('/api/two-factor/devices', [], $this->h)->assertOk()->assertJsonCount(0, 'devices');
        $this->signInWithDevice($device)->assertJsonPath('two_factor', true);
    }

    public function test_changing_the_password_forgets_the_trusted_browsers(): void
    {
        [$secret] = $this->setUpApp();
        $this->frequency('WEEKLY')->assertOk();
        $device = $this->signInAndTrust($secret);
        $this->signInWithDevice($device)->assertJsonStructure(['token']);

        $this->putJson('/api/account', ['name' => 'Olive', 'email' => 'o@acme.com', 'current_password' => 'password123', 'password' => 'newpassword99', 'password_confirmation' => 'newpassword99'], $this->h)->assertOk();
        $this->assertSame(0, DB::table('two_factor_devices')->count());

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['email' => 'o@acme.com', 'password' => 'newpassword99', 'device' => $device])->assertJsonPath('two_factor', true);
    }

    public function test_the_device_names_are_readable(): void
    {
        $name = fn (string $ua) => TwoFactor::deviceName($ua);
        $this->assertSame('Chrome on Windows', $name('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'));
        $this->assertSame('Firefox on Android', $name('Mozilla/5.0 (Android 14; Mobile; rv:121.0) Gecko/121.0 Firefox/121.0'));
        $this->assertSame('Firefox on Linux', $name('Mozilla/5.0 (X11; Linux x86_64; rv:121.0) Gecko/20100101 Firefox/121.0'));
        $this->assertSame('Safari on iPhone', $name('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1'));
        $this->assertSame('A browser', $name(''));
    }

    // ------------------------------------------------------------------ where the code is sent

    /** Sets up an email way and an SMS way (the two that can be combined; email first, so it is the preferred one). */
    protected function setUpEmailAndSms(): void
    {
        $this->postJson('/api/two-factor/email/start', [], $this->h)->assertOk();
        $this->postJson('/api/two-factor/email/confirm', ['code' => $this->emailedCode()], $this->h)->assertOk();
        $this->postJson('/api/two-factor/sms/start', ['phone' => '+61412345678'], $this->h)->assertOk();
        $this->postJson('/api/two-factor/sms/confirm', ['code' => $this->textedCode()], $this->h)->assertOk();
        $this->texts = [];
        Mail::mailer()->getSymfonyTransport()->flush();
    }

    protected function preferences(string $preferred, string $delivery)
    {
        return $this->putJson('/api/two-factor/preferences', ['preferred' => $preferred, 'delivery' => $delivery], $this->h);
    }

    public function test_the_first_way_set_up_is_the_preferred_one_and_is_listed_first(): void
    {
        $this->setUpEmailAndSms();

        $this->getJson('/api/two-factor', $this->h)->assertJsonPath('preferred', 'EMAIL')->assertJsonPath('delivery', 'PREFERRED')->assertJsonCount(2, 'deliveries');
        $this->preferences('SMS', 'PREFERRED')->assertOk()->assertJsonPath('preferred', 'SMS');

        $this->signIn()->assertJsonPath('preferred', 'SMS')->assertJsonPath('methods.0.type', 'SMS');
    }

    public function test_with_an_authenticator_app_nothing_is_sent_at_sign_in(): void
    {
        $this->setUpApp();
        Mail::mailer()->getSymfonyTransport()->flush();

        $this->signIn()->assertJsonPath('sent', [])->assertJsonPath('methods.0.type', 'TOTP');
        $this->assertSame([], $this->texts);
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_the_preferred_email_way_is_sent_a_code_at_once_and_only_that_one(): void
    {
        $this->setUpEmailAndSms();
        $this->preferences('EMAIL', 'PREFERRED')->assertOk();

        $r = $this->signIn()->assertJsonPath('sent', ['EMAIL']);
        $this->assertSame([], $this->texts); // not to the phone
        $this->verify($r->json('challenge'), 'EMAIL', $this->emailedCode())->assertOk()->assertJsonStructure(['token']);
    }

    public function test_choosing_every_way_sends_to_email_and_phone_and_either_code_works(): void
    {
        $this->setUpEmailAndSms();
        $this->preferences('EMAIL', 'ALL')->assertOk();

        $r = $this->signIn()->assertJsonPath('sent', ['EMAIL', 'SMS']);
        $email = $this->emailedCode();
        $text = $this->textedCode();

        $this->verify($r->json('challenge'), 'SMS', $email === $text ? '000001' : $email)->assertStatus(422); // the email code does not open the SMS way
        $this->verify($r->json('challenge'), 'SMS', $text)->assertOk()->assertJsonStructure(['token']);
    }

    public function test_a_way_that_is_not_set_up_cannot_be_preferred(): void
    {
        $this->setUpApp();

        $this->preferences('SMS', 'PREFERRED')->assertStatus(422)->assertJsonValidationErrors('preferred');
        $this->preferences('PHONE', 'PREFERRED')->assertStatus(422);
        $this->preferences('TOTP', 'NOBODY')->assertStatus(422);
    }

    public function test_removing_the_preferred_way_moves_the_preference_to_one_that_is_left(): void
    {
        $this->setUpEmailAndSms();

        $this->deleteJson('/api/two-factor/totp', ['password' => 'password123'], $this->h)->assertOk()->assertJsonPath('preferred', 'EMAIL');
    }

    public function test_one_button_turns_everything_off_and_needs_the_password(): void
    {
        $this->setUpEmailAndSms();
        $this->frequency('WEEKLY')->assertOk();

        $this->deleteJson('/api/two-factor', [], $this->h)->assertStatus(422);
        $this->deleteJson('/api/two-factor', ['password' => 'wrong-password'], $this->h)->assertStatus(422);
        $this->getJson('/api/two-factor', $this->h)->assertJsonPath('enabled', true);

        $this->deleteJson('/api/two-factor', ['password' => 'password123'], $this->h)->assertOk()
            ->assertJsonPath('enabled', false)->assertJsonPath('preferred', null)->assertJsonPath('frequency', 'ALWAYS')->assertJsonPath('recovery_codes_left', 0);
        $this->assertSame(0, TwoFactorMethod::count());
        $this->signIn()->assertOk()->assertJsonStructure(['token']);
    }

    public function test_the_first_way_can_set_how_often_a_code_is_asked_for_and_later_ones_cannot_change_it(): void
    {
        $this->postJson('/api/two-factor/email/start', [], $this->h)->assertOk();
        $this->postJson('/api/two-factor/email/confirm', ['code' => $this->emailedCode(), 'frequency' => 'WEEKLY'], $this->h)->assertOk()->assertJsonPath('frequency', 'WEEKLY');

        $this->postJson('/api/two-factor/sms/start', ['phone' => '+61412345678'], $this->h)->assertOk();
        $this->postJson('/api/two-factor/sms/confirm', ['code' => $this->textedCode(), 'frequency' => 'MONTHLY'], $this->h)->assertOk()->assertJsonPath('frequency', 'WEEKLY'); // changing it later needs the password
    }

    public function test_an_unknown_frequency_is_refused_when_confirming(): void
    {
        $this->postJson('/api/two-factor/email/start', [], $this->h)->assertOk();
        $this->postJson('/api/two-factor/email/confirm', ['code' => $this->emailedCode(), 'frequency' => 'YEARLY'], $this->h)->assertStatus(422)->assertJsonValidationErrors('frequency');
        $this->getJson('/api/two-factor', $this->h)->assertJsonPath('enabled', false);
    }
}
