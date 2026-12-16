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

    'engine' => [
        // One cron pass (php artisan ehm:tick) works at most this long. Keep it below the cron
        // interval and below the host's process time limit.
        'pass_seconds' => (int) env('EHM_PASS_SECONDS', 600),
        // Re-check a DELAYED message for late arrival at most this often (one login each time).
        'late_check_minutes' => (int) env('EHM_LATE_CHECK_MINUTES', 15),
        // Pause between IMAP checks for messages still on their way.
        'poll_seconds' => (int) env('EHM_POLL_SECONDS', 20),
        // Name sent in SMTP EHLO. Use the backend's public host name.
        'helo_name' => env('EHM_HELO_NAME') ?: (parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost'),
        // Optional CA bundle path; default is the system store, else Mozilla's bundle (composer/ca-bundle).
        'ca_file' => env('EHM_CA_FILE'),
        // A late test message is still recorded (history only) this long after its deadline.
        'late_arrival_hours' => 24,
        // Wait before retrying a test that failed temporarily (4xx, timeout).
        'retry_backoff_seconds' => 300,
    ],

    'alerts' => [
        // Alert emails go out through Laravel's mailer (MAIL_* settings). Extra emails wait for
        // the next pass, so a mass outage cannot flood the outgoing mailbox's hourly limit.
        'max_emails_per_pass' => (int) env('EHM_MAX_EMAILS_PER_PASS', 100),
    ],
];
