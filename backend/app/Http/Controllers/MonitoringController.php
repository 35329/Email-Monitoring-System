<?php

namespace App\Http\Controllers;

use App\Http\Present;
use App\Models\DeliveryEvent;
use App\Models\MonitoringResult;
use App\Models\MonitoringRun;
use App\Models\Project;
use App\Monitoring\RunSoon;
use App\Monitoring\TestQueue;
use App\Support\Access;
use App\Support\ApiException;
use App\Support\Audit;
use App\Support\Listing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MonitoringController
{
    public function run(Request $request): JsonResponse
    {
        $data = $request->validate(['project_id' => ['required', 'integer']]);
        $access = Access::of($request->user());
        $project = Project::find($data['project_id']) ?? throw ApiException::notFound();
        $access->require($project, 'project_admin');

        $queued = TestQueue::project($project);
        if (! $queued['existing']) {
            Audit::log($request, 'monitoring.run_queued', $project, ['run_id' => $queued['run']->id, 'accounts' => count($queued['job_ids'])]);
        }
        RunSoon::start(); // also nudges a run that was already queued
        $message = $queued['existing']
            ? 'A run for this project is already queued or running.'
            : RunSoon::message(count($queued['job_ids']).' accounts\' tests')
                .($queued['skipped'] ? " {$queued['skipped']} already had a test queued and are not repeated." : '');

        return response()->json(['run_id' => $queued['run']->id, 'job_ids' => $queued['job_ids'], 'message' => $message], $queued['existing'] ? 200 : 202);
    }

    public function runs(Request $request): array
    {
        $query = MonitoringRun::query()->with('project:id,name');
        Access::of($request->user())->scope($query->getQuery());
        foreach (['project_id', 'status', 'run_type'] as $filter) {
            if (($value = $request->query($filter)) !== null && $value !== '') {
                $query->where($filter, $value);
            }
        }

        return Listing::page($request, $query, ['created_at' => 'created_at', 'status' => 'status'], '-created_at', Present::run(...));
    }

    public function runDetail(Request $request, int $id): array
    {
        $query = MonitoringRun::query()->with(['project:id,name', 'results.emailAccount:id,email_address,employee_id', 'results.emailAccount.employee:id,full_name']);
        Access::of($request->user())->scope($query->getQuery());
        $run = $query->findOrFail($id);

        return Present::run($run) + ['results' => $run->results->map(Present::result(...))->values()->all()];
    }

    private function results(Request $request)
    {
        $query = MonitoringResult::query()->with(['emailAccount:id,email_address,employee_id', 'emailAccount.employee:id,full_name']);
        Access::of($request->user())->scope($query->getQuery());

        return $query;
    }

    public function resultIndex(Request $request): array
    {
        $query = $this->results($request);
        foreach (['run_id', 'email_account_id', 'overall_status', 'project_id'] as $filter) {
            if (($value = $request->query($filter)) !== null && $value !== '') {
                $query->where($filter, $value);
            }
        }

        return Listing::page($request, $query, ['tested_at' => 'tested_at', 'overall_status' => 'overall_status'], '-tested_at', Present::result(...));
    }

    public function resultShow(Request $request, int $id): array
    {
        return Present::result($this->results($request)->findOrFail($id));
    }

    public function deliveries(Request $request): array
    {
        $query = DeliveryEvent::query()->with('emailAccount:id,email_address');
        Access::of($request->user())->scope($query->getQuery());
        foreach (['email_account_id', 'direction', 'delivery_status', 'project_id', 'run_id'] as $filter) {
            if (($value = $request->query($filter)) !== null && $value !== '') {
                $query->where($filter, $value);
            }
        }
        if ($q = $request->query('q')) {
            $query->where('test_id', 'like', Listing::like((string) $q));
        }

        return Listing::page($request, $query, ['created_at' => 'created_at', 'delivery_status' => 'delivery_status', 'delivery_seconds' => 'delivery_seconds'], '-created_at', Present::delivery(...));
    }
}
