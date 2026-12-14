<?php

namespace App\Http;

use App\Models\Project;
use App\Support\Access;
use Illuminate\Database\Eloquent\Builder;

/** Shared, scoped queries that several controllers present the same way. */
final class Queries
{
    /** Projects with the counts Present::project() needs. Health counts active accounts only. */
    public static function projects(Access $access): Builder
    {
        $query = Project::query()->with('organization:id,name')->withCount([
            'employees',
            'emailAccounts',
            'emailAccounts as healthy_count' => fn ($q) => $q->where('is_active', true)->where('overall_status', 'HEALTHY'),
            'emailAccounts as degraded_count' => fn ($q) => $q->where('is_active', true)->where('overall_status', 'DEGRADED'),
            'emailAccounts as failed_count' => fn ($q) => $q->where('is_active', true)->where('overall_status', 'FAILED'),
            'emailAccounts as inconclusive_count' => fn ($q) => $q->where('is_active', true)->where('overall_status', 'INCONCLUSIVE'),
            'emailAccounts as unknown_count' => fn ($q) => $q->where('is_active', true)->where('overall_status', 'UNKNOWN'),
        ]);
        $access->scope($query->getQuery(), 'projects.id');

        return $query;
    }

    public static function project(Access $access, int $id): Project
    {
        return self::projects($access)->whereKey($id)->firstOrFail();
    }
}
