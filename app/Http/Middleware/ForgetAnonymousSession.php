<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only logged-in users keep a session. Laravel saves one on every request, and with the
 * 30-day lifetime (so users stay logged in) every bot hit was kept for a month: 123k files,
 * ~5,900 new a day, in Dec 2026. A guest's session holds nothing the next request needs (the
 * empty User is rebuilt every time), so it is deleted once Laravel has saved it.
 *
 * Runs outside StartSession, so the session is already saved when this sees the response.
 * Flashed data is kept for the next request: the admin pages (basic auth, so a guest here)
 * flash "Song saved" before redirecting.
 */
class ForgetAnonymousSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (!$request->hasSession()) {
            return $response;
        }

        $session = $request->session();

        // Saving moved this request's flashes from _flash.new to _flash.old, for the next request.
        if (!$session->get('user')?->isLoggedIn() && empty($session->get('_flash.old'))) {
            $session->getHandler()->destroy($session->getId());
        }

        return $response;
    }
}
