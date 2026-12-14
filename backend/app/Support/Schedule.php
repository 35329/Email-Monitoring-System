<?php

namespace App\Support;

use App\Models\Project;
use Carbon\CarbonImmutable;

final class Schedule
{
    /** Next daily run in UTC, or null when the project is not monitored. */
    public static function nextRunAt(Project $project, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        if (! $project->monitoring_enabled || $project->status !== 'active') {
            return null;
        }
        $now ??= CarbonImmutable::now();
        [$h, $m] = array_map('intval', explode(':', (string) $project->monitoring_time));
        $local = $now->setTimezone($project->timezone)->setTime($h, $m);
        if ($local <= $now) {
            $local = $local->addDay();
        }

        return $local->utc();
    }
}
