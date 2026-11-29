<?php

use App\Http\Middleware\BlockIntegrationTokens;
use App\Http\Middleware\EnsureCanWrite;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\LogActivity;
use App\Http\Middleware\WrapApiResponse;
use App\Support\ApiResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // every successful JSON answer of the dashboard API gets the standard shape (App\Support\ApiResponse)
        $middleware->api(append: [WrapApiResponse::class]);

        $middleware->alias([
            'no.integration' => BlockIntegrationTokens::class,
            'log.activity' => LogActivity::class,
            'role' => EnsureRole::class,
            'can.write' => EnsureCanWrite::class,
        ]);

        // the role checks run before the record in the address is looked up, so a person who may not do something is told so (403) whether or not the record exists
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureCanWrite::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureRole::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // errors are sent to Sentry when SENTRY_LARAVEL_DSN is set; without it nothing is sent anywhere
        Integration::handles($exceptions);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // every failure of the API, including abort() and validation, is answered in the standard failure shape
        $exceptions->render(function (Throwable $e, Request $request) {
            return $request->is('api/*') || $request->expectsJson() ? ApiResponse::fromException($e) : null;
        });
    })->create();
