<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->rateLimits();

        // the emailed link opens the app's own "choose a new password" page
        ResetPassword::createUrlUsing(fn ($user, string $token) => rtrim((string) config('services.mail_oauth.frontend_url'), '/').'/reset-password?token='.$token.'&email='.urlencode($user->getEmailForPasswordReset()));

        // SMTP login with an OAuth access token instead of a password (Gmail / Microsoft 365 "connect your account")
        Mail::extend('xoauth2', function (array $config) {
            $transport = new EsmtpTransport($config['host'], (int) ($config['port'] ?? 587));
            $transport->setUsername($config['username']);
            $transport->setPassword($config['password']); // the access token
            $transport->setAuthenticators([new XOAuth2Authenticator()]);

            return $transport;
        });
    }

    /**
     * The limits on how often things can be asked for. Named here so the routes only say which one applies:
     *  - login: five tries a minute for one email from one address (so a password cannot be guessed), and thirty from one address in all
     *  - password-reset: asking for a link: three a minute from one address, and five for one email
     *  - password-reset-submit: choosing the new password: ten a minute from one address (a mistyped link or password is not a reason to be locked out)
     *  - api: the dashboard API, for each signed-in person (or address, when not signed in)
     *  - heavy: exports and the like, which read a lot at once
     */
    protected function rateLimits(): void
    {
        $who = fn (Request $r) => $r->user()?->id ?: $r->ip();

        RateLimiter::for('login', fn (Request $r) => [
            Limit::perMinute(5)->by('login|'.strtolower((string) $r->input('email')).'|'.$r->ip()),
            Limit::perMinute(30)->by('login-ip|'.$r->ip()),
        ]);
        RateLimiter::for('password-reset', fn (Request $r) => [
            Limit::perMinute(3)->by('reset-ip|'.$r->ip()),
            Limit::perMinute(5)->by('reset|'.strtolower((string) $r->input('email'))),
        ]);
        RateLimiter::for('two-factor', fn (Request $r) => Limit::perMinute(10)->by('2fa|'.($r->input('challenge') ? hash('sha256', (string) $r->input('challenge')) : $r->user()?->id).'|'.$r->ip())); // trying codes
        RateLimiter::for('two-factor-send', fn (Request $r) => Limit::perMinute(3)->by('2fa-send|'.($r->input('challenge') ? hash('sha256', (string) $r->input('challenge')) : $r->user()?->id).'|'.$r->ip())); // asking for a code to be sent (it costs an email or a text)
        RateLimiter::for('password-reset-submit', fn (Request $r) => Limit::perMinute(10)->by('reset-submit|'.$r->ip()));
        RateLimiter::for('webhooks', fn (Request $r) => Limit::perMinute(600)->by('hook|'.$r->route('integration'))); // one connection's events: Stripe can send bursts, but not endlessly
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute((int) config('app.api_rate_limit', 600))->by('api|'.$who($r)));
        RateLimiter::for('heavy', fn (Request $r) => Limit::perMinute(20)->by('heavy|'.$who($r)));
    }
}
