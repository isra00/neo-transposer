<?php

use App\Http\Middleware\ForgetAnonymousSession;
use App\Http\Middleware\SkipBrowserMonitoringOnRedirects;
use App\Support\LocaleAutodetector;
use App\Support\TrustedProxies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php'
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Only X-Forwarded-For is taken from the proxies: the scheme is already forced to https.
        $middleware->trustProxies(
            at: TrustedProxies::from(env('NT_TRUSTED_PROXIES')),
            headers: Request::HEADER_X_FORWARDED_FOR,
        );

        // CSRF verification is disabled on every route by request. The middleware still runs
        // in the `web` group, but the wildcard exemption makes it a no-op, so every POST —
        // login, /set-user-data, /feedback, and the admin song writes — now accepts requests
        // with no token or a forged one, whatever origin they come from.
        //
        // To restore protection, drop the `except` argument (or this call entirely): the
        // Blade forms still emit @csrf and the AJAX /feedback payload still merges
        // csrf_token(), so nothing else has to change. See tests/integration/CsrfProtectionTest.
        $middleware->preventRequestForgery(except: ['*']);

        // Prepended so it wraps StartSession and sees the session already saved.
        $middleware->web(prepend: [ForgetAnonymousSession::class]);

        // Global, so it also covers the redirects of routes outside the `web` group.
        $middleware->append(SkipBrowserMonitoringOnRedirects::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (Throwable $e, Request $request) {
            // A locale URL keeps its language even if the error came before SetLocaleFromUrl ran
            // (the throttle runs first); only routes without one guess it.
            $locale = $request->route()?->parameter('locale');
            if (in_array($locale, array_keys(config('nt.languages')), true)) {
                app()->setLocale($locale);
            } else {
                app(LocaleAutodetector::class)->detect($request);
            }

            return null;
        });
    })
    ->withExceptions(function (Exceptions $exceptions) {
        Integration::handles($exceptions);
    })->create();
