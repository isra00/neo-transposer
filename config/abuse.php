<?php

/*
 * Protection against request floods and scripted logins (incident 2026-11-21).
 *
 * Every protection has a mode, so it can be rolled out without blocking real users:
 *   off     - does nothing
 *   shadow  - only logs "would block" warnings to the Laravel log
 *   enforce - blocks with a 429 page and logs "blocked" warnings (once per IP and window)
 */
return [

    // Per-IP throttle on POST /{locale}/login, POST /set-user-data and POST /feedback.
    'rate_limit_mode' => env('NT_RATE_LIMIT_MODE', 'shadow'),

    // Per minute, plus per hour where a slow, steady script is the risk. The busiest real hour
    // on the whole site had 73 logins (2026-10-07); the 2026-11-21 incident had 5,146 in one hour.
    'rate_limits' => [
        'login'         => ['per_minute' => 20, 'per_hour' => 60],
        'set-user-data' => ['per_minute' => 30, 'per_hour' => 60],
        // Real users send at most ~3/min; the page silently ignores a 429 here, so leave headroom.
        'feedback'      => ['per_minute' => 10],
    ],
];
