<?php

declare(strict_types=1);

return [
    'name' => env('SESSION_NAME', 'ngc_session'),

    // Upper bound for PHP's own session lifetime (minutes). The sign-in idle
    // timeout itself is the "security.session_idle_minutes" system setting;
    // keep this value equal to or higher than that setting.
    'idle_minutes' => (int) env('SESSION_IDLE_MINUTES', 30),

    // A sign-in ends after this many hours even if the user stays active.
    'absolute_hours' => (int) env('SESSION_ABSOLUTE_HOURS', 12),

    // Send the cookie over HTTPS only. Must be true in production.
    'secure' => (bool) env('SESSION_SECURE', false),

    // Session files are kept inside storage/, not the shared system temp folder.
    'save_path' => storage_path('sessions'),
];
