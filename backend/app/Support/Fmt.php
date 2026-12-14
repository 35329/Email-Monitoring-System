<?php

namespace App\Support;

use Carbon\CarbonInterface;

final class Fmt
{
    /** ISO-8601 UTC, second precision: 2026-12-14T09:00:00Z */
    public static function iso(?CarbonInterface $date): ?string
    {
        return $date?->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** "09:00:00" -> "09:00" */
    public static function hhmm(?string $time): ?string
    {
        return $time === null ? null : substr($time, 0, 5);
    }
}
