<?php

namespace App\Http\Controllers;

use App\Http\Present;
use App\Http\Queries;
use App\Models\EmailAccount;
use App\Models\MonitoringRun;
use App\Models\Project;
use App\Models\ProjectNotificationSetting;
use App\Support\Access;
use App\Support\ApiException;
use App\Support\Audit;
use App\Support\Listing;
use App\Support\Schedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProjectController
{
    public const NOTIFICATION_TYPES = [
        'ACCOUNT_FAILED', 'INCOMING_FAILED', 'OUTGOING_FAILED', 'CREDENTIALS_REJECTED',
        'PROVIDER_FAILURES', 'MONITORING_INFRASTRUCTURE', 'RECOVERED', 'DAILY_REPORT',
    ];

    public function index(Request $request): array
    {
        $query = Queries::projects(Access::of($request->user()));
        if ($q = $request->query('q')) {
            $query->where('projects.name', 'like', Listing::like((string) $q));
        }
        foreach (['organization_id', 'status'] as $filter) {
            if (($value = $request->query($filter)) !== null && $value !== '') {
                $query->where("projects.{$filter}", $value);
            }
        }

        return Listing::page($request, $query, ['name' => 'projects.name', 'created_at' => 'projects.created_at', 'status' => 'projects.status', 'last_run_at' => 'projects.last_run_at'], 'name', Present::project(...));
    }

    public function show(Request $request, int $id): array
    {
        return Present::project(Queries::project(Access::of($request->user()), $id));
    }

    private function validated(Request $request, Access $access, ?Project $project = null): array
    {
        $data = $request->validate([
            'organization_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:150',
                Rule::unique('projects', 'name')->where('organization_id', (int) $request->input('organization_id'))->ignore($project?->id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'timezone' => ['required', 'timezone:all'],
            'monitoring_enabled' => ['required', 'boolean'],
            'monitoring_time' => ['required', 'date_format:H:i'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);
        // Same answer for "no such organization" and "not yours": never reveal existence.
        if (! $access->isOrgAdmin((int) $data['organization_id'])) {
            throw ValidationException::withMessages(['organization_id' => 'Choose an organization you manage.']);
        }

        return $data;
    }

    public function store(Request $request): JsonResponse
    {
        $access = Access::of($request->user());
        $data = $this->validated($request, $access);
        $project = new Project($data);
        $project->next_run_at = Schedule::nextRunAt($project);
        $project->save();
        Audit::log($request, 'project.created', $project, ['name' => $project->name]);

        return response()->json(Present::project(Queries::project(Access::of($request->user()), $project->id)), 201);
    }

    public function update(Request $request, int $id): array
    {
        $access = Access::of($request->user());
        $project = Queries::project($access, $id);
        if (! $access->isOrgAdmin($project->organization_id)) {
            throw ApiException::forbidden();
        }
        $data = $this->validated($request, $access, $project);
        $project = Project::findOrFail($id);
        $project->fill($data);
        $project->next_run_at = Schedule::nextRunAt($project);
        $project->save();
        Audit::log($request, 'project.updated', $project, ['changed' => array_keys($project->getChanges())]);

        return Present::project(Queries::project($access, $id));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $access = Access::of($request->user());
        $project = Queries::project($access, $id);
        if (! $access->isOrgAdmin($project->organization_id)) {
            throw ApiException::forbidden();
        }
        if (EmailAccount::where('project_id', $id)->exists()) {
            throw ApiException::conflict('has_accounts', 'This project has email accounts. Set it to inactive instead, or delete its accounts first.');
        }
        if ($project->employees_count > 0) {
            throw ApiException::conflict('has_employees', 'Delete this project\'s employees first, or set the project to inactive.');
        }
        if (MonitoringRun::where('project_id', $id)->exists()) {
            throw ApiException::conflict('has_history', 'This project has monitoring history. Set it to inactive instead.');
        }
        Project::whereKey($id)->delete();
        Audit::log($request, 'project.deleted', $project, ['name' => $project->name]);

        return response()->json(null, 204);
    }

    private function settingsFor(int $projectId): array
    {
        $s = ProjectNotificationSetting::find($projectId);

        return [
            'project_id' => $projectId,
            'enabled' => $s?->enabled ?? true,
            'recipients' => $s?->recipients ?? [],
            'types' => $s?->types ?? ['ACCOUNT_FAILED', 'CREDENTIALS_REJECTED', 'MONITORING_INFRASTRUCTURE', 'RECOVERED', 'DAILY_REPORT'],
            'min_severity' => $s?->min_severity ?? 'MEDIUM',
            'daily_report' => $s?->daily_report ?? true,
        ];
    }

    public function notificationSettings(Request $request, int $id): array
    {
        $project = Project::findOrFail($id);
        if (! Access::of($request->user())->canSeeProject($project->id)) {
            throw ApiException::notFound();
        }

        return $this->settingsFor($id);
    }

    public function saveNotificationSettings(Request $request, int $id): array
    {
        $access = Access::of($request->user());
        $project = Project::findOrFail($id);
        $access->require($project, 'project_admin');
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'recipients' => ['present', 'array', 'max:20'],
            'recipients.*' => ['email:rfc', 'max:191', 'distinct'],
            'types' => ['present', 'array'],
            'types.*' => [Rule::in(self::NOTIFICATION_TYPES), 'distinct'],
            'min_severity' => ['required', Rule::in(['LOW', 'MEDIUM', 'HIGH', 'CRITICAL'])],
            'daily_report' => ['required', 'boolean'],
        ]);
        $data['recipients'] = array_values(array_map('strtolower', $data['recipients']));
        ProjectNotificationSetting::updateOrCreate(['project_id' => $id], $data);
        Audit::log($request, 'project.notification_settings_updated', $project, ['recipients' => count($data['recipients'])]);

        return $this->settingsFor($id);
    }
}
