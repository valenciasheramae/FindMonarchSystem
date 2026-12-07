<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Administrative Session Idle Timeout
    |--------------------------------------------------------------------------
    |
    | Maximum idle duration (in minutes) before an authenticated Administrator
    | or Map Editor session is invalidated and requires re-authentication.
    | Separate from public 8-hour QR navigation_sessions.
    |
    */
    'admin_idle_timeout_minutes' => (int) env('ADMIN_IDLE_TIMEOUT_MINUTES', 30),
];
