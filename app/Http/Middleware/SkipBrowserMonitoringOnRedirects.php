<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * New Relic's PHP agent injects its ~80 KB browser script into every HTML response, including
 * the small body of the redirects, which browsers never run. It is turned off only for those:
 * the call applies to the current request, and the pages keep their browser monitoring.
 */
class SkipBrowserMonitoringOnRedirects
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // The agent is only installed in the prod image.
        if ($response->isRedirection() && function_exists('newrelic_disable_autorum')) {
            newrelic_disable_autorum();
        }

        return $response;
    }
}
