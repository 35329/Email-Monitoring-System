<?php

namespace App\Alerts;

use App\Models\ProjectNotificationSetting;

final class NotificationSettings
{
    public const DEFAULT_TYPES = ['ACCOUNT_FAILED', 'CREDENTIALS_REJECTED', 'MONITORING_INFRASTRUCTURE', 'RECOVERED', 'DAILY_REPORT'];

    /** A project's alert settings, with defaults when none were saved. */
    public static function forProject(int $projectId): array
    {
        $s = ProjectNotificationSetting::find($projectId);

        return [
            'project_id' => $projectId,
            'enabled' => $s?->enabled ?? true,
            'recipients' => $s?->recipients ?? [],
            'types' => $s?->types ?? self::DEFAULT_TYPES,
            'min_severity' => $s?->min_severity ?? 'MEDIUM',
            'daily_report' => $s?->daily_report ?? true,
        ];
    }
}
