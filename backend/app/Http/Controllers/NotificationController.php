<?php

namespace App\Http\Controllers;

use App\Http\Present;
use App\Models\NotificationLog;
use App\Support\Access;
use App\Support\Listing;
use Illuminate\Http\Request;

class NotificationController
{
    public function index(Request $request): array
    {
        $access = Access::of($request->user());
        $query = NotificationLog::query()->with('project:id,name');
        // Platform-wide notifications (no project) are for super admins only.
        if (! $access->isSuper()) {
            $query->whereNotNull('project_id');
            $access->scope($query->getQuery());
        }
        foreach (['project_id', 'status', 'notification_type'] as $filter) {
            if (($value = $request->query($filter)) !== null && $value !== '') {
                $query->where($filter, $value);
            }
        }

        return Listing::page($request, $query, ['created_at' => 'created_at', 'status' => 'status'], '-created_at', Present::notification(...));
    }
}
