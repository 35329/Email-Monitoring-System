<?php

namespace App\Monitoring;

use App\Models\EmailAccount;
use App\Models\MonitoringJob;
use App\Models\MonitoringRun;
use App\Models\Project;
use App\Support\ApiException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Puts tests in the MySQL work queue. The cron worker (App\\Monitoring\\Worker) claims and runs them.
 * Duplicate protection is in the schema: one active job per account, one active project-wide
 * run per project (unique "active_*" columns), so double clicks and races cannot pile up work.
 */
final class TestQueue
{
    /** @return array{run: MonitoringRun, job_ids: int[]} */
    public static function account(EmailAccount $account, string $type): array
    {
        if (! $account->is_active) {
            throw ApiException::conflict('account_inactive', 'This account is not being monitored. Activate it first.');
        }

        return DB::transaction(function () use ($account, $type) {
            $run = MonitoringRun::create([
                'project_id' => $account->project_id, 'run_type' => 'manual', 'status' => 'QUEUED',
                'total_accounts' => 1, 'pending_accounts' => 1,
            ]);
            try {
                $job = MonitoringJob::create([
                    'run_id' => $run->id, 'email_account_id' => $account->id, 'job_type' => $type,
                    'active_account_id' => $account->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new ApiException(429, 'test_already_queued', 'A test for this account is already queued or running.');
            }

            return ['run' => $run, 'job_ids' => [$job->id]];
        });
    }

    /** @return array{run: MonitoringRun, job_ids: int[], skipped: int, existing: bool} */
    public static function project(Project $project, string $runType = 'manual'): array
    {
        return DB::transaction(function () use ($project, $runType) {
            $existing = MonitoringRun::where('active_project_id', $project->id)->lockForUpdate()->first();
            if ($existing) {
                $ids = MonitoringJob::where('run_id', $existing->id)->pluck('id')->all();

                return ['run' => $existing, 'job_ids' => $ids, 'skipped' => 0, 'existing' => true];
            }
            $accountIds = EmailAccount::where('project_id', $project->id)->where('is_active', true)->pluck('id')->all();
            if (! $accountIds) {
                throw ApiException::conflict('no_active_accounts', 'This project has no active email accounts to test.');
            }
            $run = MonitoringRun::create([
                'project_id' => $project->id, 'run_type' => $runType, 'status' => 'QUEUED',
                'active_project_id' => $project->id,
            ]);
            $jobIds = [];
            foreach ($accountIds as $accountId) {
                try {
                    $jobIds[] = MonitoringJob::create([
                        'run_id' => $run->id, 'email_account_id' => $accountId, 'job_type' => 'full',
                        'active_account_id' => $accountId,
                    ])->id;
                } catch (UniqueConstraintViolationException) {
                    // Already has a test queued or running; it is not repeated.
                }
            }
            if (! $jobIds) {
                throw ApiException::conflict('already_queued', 'Every active account in this project already has a test queued.');
            }
            $run->update(['total_accounts' => count($jobIds), 'pending_accounts' => count($jobIds)]);

            return ['run' => $run, 'job_ids' => $jobIds, 'skipped' => count($accountIds) - count($jobIds), 'existing' => false];
        });
    }
}
