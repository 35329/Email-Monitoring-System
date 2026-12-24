<?php

namespace App\Monitoring;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Starts a short monitoring pass for a test someone just queued, so they don't wait for cron.
 *
 * It runs after the response has been sent (Laravel's defer: the web server's finish-request call
 * on LiteSpeed/PHP-FPM), within the same PHP request: no worker, daemon or queue service. ehm:tick
 * takes the cron's MySQL lock, so if a cron pass is already running this one stops at once and the
 * cron pass picks the test up instead. Whatever this short pass does not finish, the next cron pass does.
 */
final class RunSoon
{
    public static function enabled(): bool
    {
        return (bool) config('ehm.engine.run_tests_now', true);
    }

    /** The sentence the dashboard shows after a test was queued. */
    public static function message(string $what): string
    {
        return self::enabled()
            ? "{$what} started. Results usually appear within a minute; slow deliveries are checked again at the next scheduler pass."
            : "{$what} queued. It runs at the next scheduler pass (every ".config('ehm.cron_interval_minutes').' minutes).';
    }

    public static function start(): void
    {
        if (! self::enabled()) {
            return;
        }
        $seconds = max(30, (int) config('ehm.engine.run_tests_now_seconds', 60));
        defer(function () use ($seconds) {
            try {
                Artisan::call('ehm:tick', ['--seconds' => $seconds]);
            } catch (Throwable $e) { // the cron pass will do it instead
                Log::warning('Immediate test pass failed', ['exception' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }, 'ehm-run-soon');
    }
}
