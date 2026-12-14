<?php

// Email Health Monitor settings that come from the environment. Settings an admin can change
// at runtime live in the app_settings table (see App\Support\MonitoringSettings).
return [
    'frontend_url' => rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/'),

    // base64 of 32 random bytes; encrypts saved SMTP/IMAP passwords. Never stored in the DB.
    'credential_key' => env('EHM_CREDENTIAL_KEY'),

    // What the host's cron allows. Read-only in the UI.
    'cron_interval_minutes' => (int) env('EHM_CRON_INTERVAL_MINUTES', 15),

    // Mail ports the platform will ever connect to (SSRF guard). Port 25 is never used.
    'allowed_ports' => [
        'smtp' => [465 => 'ssl', 587 => 'starttls'],
        'imap' => [993 => 'ssl'],
    ],

    'login' => [
        'max_attempts_per_email' => 5,
        'max_attempts_per_ip' => 20,
        'decay_seconds' => 900,
    ],

    // Invitation / set-password links stay valid this long.
    'invite_hours' => (int) env('EHM_INVITE_HOURS', 72),
];
