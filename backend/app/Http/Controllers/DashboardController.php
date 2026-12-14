<?php

namespace App\Http\Controllers;

use App\Http\Present;
use App\Http\Queries;
use App\Models\Diagnostic;
use App\Models\EmailAccount;
use App\Models\MonitoringMailbox;
use App\Models\MonitoringResult;
use App\Models\Organization;
use App\Models\Project;
use App\Support\Access;
use App\Support\Fmt;
use App\Support\Providers;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class DashboardController
{
    private const HEALTH_KEYS = ['HEALTHY' => 'healthy', 'DEGRADED' => 'degraded', 'FAILED' => 'failed', 'INCONCLUSIVE' => 'inconclusive', 'UNKNOWN' => 'unknown'];

    public function summary(Request $request): array
    {
        $access = Access::of($request->user());

        $orgs = Organization::query();
        $access->scopeOrganizations($orgs->getQuery());
        $projects = Project::query();
        $access->scope($projects->getQuery(), 'id');
        $accounts = EmailAccount::query();
        $access->scope($accounts->getQuery());

        $health = array_fill_keys(array_values(self::HEALTH_KEYS), 0);
        foreach ((clone $accounts)->where('is_active', true)->selectRaw('overall_status, count(*) as n')->groupBy('overall_status')->pluck('n', 'overall_status') as $status => $n) {
            $health[self::HEALTH_KEYS[$status]] = (int) $n;
        }

        $from = CarbonImmutable::now('UTC')->startOfDay()->subDays(13);
        $results = MonitoringResult::query()->where('tested_at', '>=', $from);
        $access->scope($results->getQuery());
        $byDay = [];
        foreach ($results->selectRaw('DATE(tested_at) as d, overall_status, count(*) as n')->groupBy('d', 'overall_status')->toBase()->get() as $row) {
            $byDay[$row->d][$row->overall_status] = (int) $row->n;
        }
        $trend = [];
        for ($i = 0; $i < 14; $i++) {
            $d = $from->addDays($i)->toDateString();
            $trend[] = [
                'date' => $d,
                'healthy' => $byDay[$d]['HEALTHY'] ?? 0,
                'degraded' => $byDay[$d]['DEGRADED'] ?? 0,
                'failed' => $byDay[$d]['FAILED'] ?? 0,
                'inconclusive' => $byDay[$d]['INCONCLUSIVE'] ?? 0,
            ];
        }

        $lastRun = (clone $projects)->max('last_run_at');
        $nextRun = (clone $projects)->where('status', 'active')->where('monitoring_enabled', true)->min('next_run_at');

        return [
            'organizations' => $orgs->count(),
            'projects' => $projects->count(),
            'email_accounts' => $accounts->count(),
            'health' => $health,
            'last_run_at' => $lastRun ? Fmt::iso(Carbon::parse($lastRun, 'UTC')) : null,
            'next_run_at' => $nextRun ? Fmt::iso(Carbon::parse($nextRun, 'UTC')) : null,
            'monitoring_mailbox_ok' => MonitoringMailbox::whereNull('project_id')->where('status', 'OK')->exists(),
            'trend' => $trend,
        ];
    }

    public function project(Request $request, int $id): array
    {
        $access = Access::of($request->user());
        $project = Queries::project($access, $id);

        $direction = function (string $column) use ($id) {
            $counts = EmailAccount::where('project_id', $id)->where('is_active', true)
                ->selectRaw("{$column} as s, count(*) as n")->groupBy($column)->pluck('n', 's');
            $pass = (int) ($counts['PASS'] ?? 0);
            $failed = (int) ($counts['FAILED'] ?? 0);

            return ['pass' => $pass, 'failed' => $failed, 'other' => (int) $counts->sum() - $pass - $failed];
        };

        $diagnostics = Diagnostic::with(['project:id,name', 'emailAccount:id,email_address'])
            ->where('project_id', $id)->latest()->orderByDesc('id')->limit(5)->get();

        return [
            'project' => Present::project($project),
            'incoming' => $direction('incoming_status'),
            'outgoing' => $direction('outgoing_status'),
            'recent_diagnostics' => $diagnostics->map(Present::diagnostic(...))->values()->all(),
        ];
    }

    public function providerHealth(Request $request): array
    {
        $access = Access::of($request->user());
        $accounts = EmailAccount::query()->where('is_active', true);
        $access->scope($accounts->getQuery());
        $byProvider = $accounts->selectRaw("provider,
                count(*) as accounts,
                sum(overall_status = 'HEALTHY') as healthy,
                sum(overall_status in ('FAILED', 'DEGRADED')) as failing")
            ->groupBy('provider')->toBase()->get()->keyBy('provider');

        // Pass rate over decided results only: INCONCLUSIVE/UNKNOWN are not the provider's fault.
        $results = MonitoringResult::query()
            ->join('email_accounts', 'email_accounts.id', '=', 'monitoring_results.email_account_id')
            ->where('monitoring_results.tested_at', '>=', now()->subDays(7))
            ->whereIn('monitoring_results.overall_status', ['HEALTHY', 'DEGRADED', 'FAILED']);
        $access->scope($results->getQuery(), 'monitoring_results.project_id');
        $rates = $results->selectRaw("email_accounts.provider as provider, count(*) as total, sum(monitoring_results.overall_status = 'HEALTHY') as passed")
            ->groupBy('email_accounts.provider')->toBase()->get()->keyBy('provider');

        $out = [];
        foreach (Providers::LABELS as $provider => $label) {
            $row = $byProvider[$provider] ?? null;
            if (! $row) {
                continue;
            }
            $rate = $rates[$provider] ?? null;
            $out[] = [
                'provider' => $provider,
                'label' => $label,
                'accounts' => (int) $row->accounts,
                'healthy' => (int) $row->healthy,
                'failing' => (int) $row->failing,
                'pass_rate' => $rate && $rate->total > 0 ? round($rate->passed / $rate->total, 4) : null,
            ];
        }

        return $out;
    }
}
