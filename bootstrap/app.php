<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Console\Scheduling\Schedule;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin' => \App\Http\Middleware\AdminMiddleware::class,
            'demo' => \App\Http\Middleware\DemoAuthenticate::class,
        ]);

        // Laravel re-sorts route middleware by a priority map — middleware
        // not in the map run AFTER every listed one, so 'demo' would run
        // after 'auth' regardless of declaration order. Give it an explicit
        // slot before AuthenticatesRequests so the kv_demo cookie can
        // authenticate the demo account before the auth check.
        $middleware->priority([
            \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\DemoAuthenticate::class,
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class,
            \Illuminate\Contracts\Session\Middleware\AuthenticatesSessions::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \Illuminate\Auth\Middleware\Authorize::class,
        ]);

        $middleware->trustProxies(at: '*');

        // Canonical https://kamverify.com — www/http variants redirect
        // before sessions, cookies or CSRF see a different origin.
        // Appended so TrustProxies has already resolved X-Forwarded-Proto
        // — checking secure() any earlier would loop behind the proxy.
        $middleware->append(\App\Http\Middleware\CanonicalHost::class);

        // Payment provider webhooks are server-to-server POSTs — they cannot
        // carry a CSRF token. Exempt only the webhook namespace; every other
        // POST (customer, admin, auth) remains CSRF-protected.
        $middleware->validateCsrfTokens(except: [
            'webhooks/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('orders:check-expired')->everyMinute();
        $schedule->command('savings:process')->daily();
        $schedule->command('catalog:warm')->everyFiveMinutes()->withoutOverlapping();
    })
    ->create();
