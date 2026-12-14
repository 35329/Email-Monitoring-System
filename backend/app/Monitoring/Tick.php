<?php

namespace App\Monitoring;

use App\Alerts\Alerts;
use App\Http\Controllers\SettingsController;
use App\Models\AppSetting;
use App\Models\DeliveryEvent;
use App\Models\Diagnostic;
use App\Models\Incident;
use App\Models\MonitoringResult;
use App\Models\MonitoringRun;
use App\Models\NotificationLog;
use App\Models\Project;
use App\Support\ApiException;
use App\Support\Schedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** One cron pass: schedule due projects, run the worker, clean up old history once a day. */
final class Tick
{
    public function __construct(
        private readonly Worker $worker,
        private readonly ?Alerts $alerts = null,
        private readonly ?Helpers $helpers = null,
    ) {}

    /** @return array<string, int> */
    public function run(int $budgetSeconds): array
    {
        $scheduled = $this->scheduleDueProjects();
        $started = $this->helpers?->start(Helpers::wanted(), (int) ($budgetSeconds * Worker::SEND_SHARE)) ?? 0;
        try {
            $stats = $this->worker->pass($budgetSeconds);
        } finally {
            $orphans = $this->worker->releaseOrphans($this->helpers?->wait() ?? []);
        }
        $stats['helpers'] = $started;
        $stats['jobs_requeued'] = $orphans;
        $alerts = [];
        if ($this->alerts) {
            try {
                $alerts = $this->alerts->afterPass();
            } catch (Throwable $e) { // a mail problem must never stop monitoring
                Log::error('Alerts failed', ['exception' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }
        $removed = $this->cleanUpHistory();
        // Heartbeat: shown in Settings and checked by ehm:doctor, so a stopped cron is noticed.
        AppSetting::updateOrCreate(['key' => 'cron'], ['value' => ['last_tick_at' => now()->toIso8601String()]]);

        return ['scheduled_runs' => $scheduled] + $stats + $alerts + ['history_rows_removed' => $removed];
    }

    /** Daily runs: projects whose next_run_at has passed get a scheduled run, then move to tomorrow. */
    public function scheduleDueProjects(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now('UTC');
        $count = 0;
        $due = Project::where('status', 'active')->where('monitoring_enabled', true)
            ->where(fn ($q) => $q->whereNull('next_run_at')->orWhere('next_run_at', '<=', $now))->get();
        foreach ($due as $project) {
            if ($project->next_run_at !== null) { // null: newly enabled, just set the first time
                try {
                    $result = TestQueue::project($project, 'scheduled');
                    $count += $result['existing'] ? 0 : 1;
                } catch (ApiException $e) {
                    // no active accounts, or every account is already being tested
                    Log::info('Scheduled run skipped', ['project_id' => $project->id, 'reason' => $e->errorCode]);
                }
            }
            $project->forceFill(['next_run_at' => Schedule::nextRunAt($project, $now)])->save();
        }

        return $count;
    }

    /** Removes history older than the retention setting, once a day, in small batches. */
    public function cleanUpHistory(): int
    {
        $marker = storage_path('app/ehm-retention-'.now()->format('Ymd'));
        if (is_file($marker)) {
            return 0;
        }
        @touch($marker);
        $cutoff = now()->subDays((int) SettingsController::monitoringSettings()['history_retention_days']);
        $removed = 0;
        foreach ([
            MonitoringResult::where('tested_at', '<', $cutoff),
            DeliveryEvent::where('created_at', '<', $cutoff),
            Diagnostic::where('created_at', '<', $cutoff),
            NotificationLog::where('created_at', '<', $cutoff),
            Incident::whereNull('open_key')->where('resolved_at', '<', $cutoff),
        ] as $query) {
            do {
                $n = (clone $query)->limit(1000)->delete();
                $removed += $n;
            } while ($n === 1000);
        }
        // Runs whose results are all gone (finished runs only).
        $removed += MonitoringRun::whereNull('active_project_id')->where('created_at', '<', $cutoff)
            ->whereDoesntHave('results')->limit(1000)->delete();
        foreach (glob(storage_path('app/ehm-retention-*')) ?: [] as $old) {
            if ($old !== $marker) {
                @unlink($old);
            }
        }

        return $removed;
    }
}
