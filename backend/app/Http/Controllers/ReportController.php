<?php

namespace App\Http\Controllers;

use App\Models\Diagnostic;
use App\Models\MonitoringResult;
use App\Models\Project;
use App\Support\Access;
use App\Support\ApiException;
use App\Support\Providers;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController
{
    private const HEALTH_KEYS = ['HEALTHY' => 'healthy', 'DEGRADED' => 'degraded', 'FAILED' => 'failed', 'INCONCLUSIVE' => 'inconclusive', 'UNKNOWN' => 'unknown'];

    /** @return Collection<int, Project> */
    private function projects(Request $request): Collection
    {
        $filters = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'project_id' => ['nullable', 'integer'],
            'organization_id' => ['nullable', 'integer'],
        ]);
        $query = Project::query()->with('organization:id,name')->join('organizations', 'organizations.id', '=', 'projects.organization_id')
            ->select('projects.*')->orderBy('organizations.name')->orderBy('projects.name');
        Access::of($request->user())->scope($query->getQuery(), 'projects.id');
        if (! empty($filters['project_id'])) {
            $query->where('projects.id', $filters['project_id']);
        }
        if (! empty($filters['organization_id'])) {
            $query->where('projects.organization_id', $filters['organization_id']);
        }

        return $query->get();
    }

    /** One project's day, counted in the project's own timezone. */
    private function row(Project $project, string $date): array
    {
        $start = CarbonImmutable::parse($date, $project->timezone)->startOfDay();
        $range = [$start->utc(), $start->addDay()->utc()];

        // The latest result per account that day.
        $latest = MonitoringResult::with('emailAccount:id,provider')
            ->where('project_id', $project->id)->where('tested_at', '>=', $range[0])->where('tested_at', '<', $range[1])
            ->orderBy('tested_at')->orderBy('id')->get()->keyBy('email_account_id');

        $health = array_fill_keys(array_values(self::HEALTH_KEYS), 0);
        $providers = [];
        foreach ($latest as $r) {
            $health[self::HEALTH_KEYS[$r->overall_status]]++;
            $p = $r->emailAccount->provider;
            $providers[$p] ??= ['provider' => $p, 'label' => Providers::LABELS[$p], 'accounts' => 0, 'failures' => 0];
            $providers[$p]['accounts']++;
            if (in_array($r->overall_status, ['FAILED', 'DEGRADED'], true)) {
                $providers[$p]['failures']++;
            }
        }

        $diagnostics = Diagnostic::where('project_id', $project->id)->where('category', '!=', 'HEALTHY')
            ->where('created_at', '>=', $range[0])->where('created_at', '<', $range[1]);
        $errors = (clone $diagnostics)->selectRaw('category, count(*) as n')->groupBy('category')->orderByDesc('n')
            ->toBase()->get()->map(fn ($e) => ['category' => $e->category, 'count' => (int) $e->n])->all();
        $actions = (clone $diagnostics)->orderByRaw("FIELD(severity, 'CRITICAL', 'HIGH', 'MEDIUM', 'LOW')")
            ->limit(50)->pluck('recommended_action')->unique()->take(5)->values()->all();

        return [
            'date' => $date,
            'organization_id' => $project->organization_id,
            'organization_name' => $project->organization->name,
            'project_id' => $project->id,
            'project_name' => $project->name,
            'total_accounts' => $latest->count(),
            'health' => $health,
            'incoming_failures' => $latest->where('incoming_status', 'FAILED')->count(),
            'outgoing_failures' => $latest->where('outgoing_status', 'FAILED')->count(),
            'providers' => array_values($providers),
            'errors' => $errors,
            'recommended_actions' => $actions,
        ];
    }

    public function daily(Request $request): array
    {
        $date = (string) $request->query('date');

        return $this->projects($request)->map(fn (Project $p) => $this->row($p, $date))->values()->all();
    }

    public function project(Request $request, int $id): array
    {
        $data = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $from = CarbonImmutable::parse($data['from']);
        $to = CarbonImmutable::parse($data['to']);
        if ($from->diffInDays($to) > 92) {
            throw new ApiException(422, 'validation_error', 'Choose at most 93 days.');
        }
        $project = Project::with('organization:id,name')->findOrFail($id);
        if (! Access::of($request->user())->canSeeProject($project->id)) {
            throw ApiException::notFound();
        }
        $rows = [];
        for ($d = $from; $d <= $to; $d = $d->addDay()) {
            $rows[] = $this->row($project, $d->toDateString());
        }

        return $rows;
    }

    public function export(Request $request): StreamedResponse
    {
        $request->validate(['format' => ['nullable', 'in:csv']]);
        $date = (string) $request->query('date');
        $rows = $this->projects($request)->map(fn (Project $p) => $this->row($p, $date));

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['date', 'organization', 'project', 'accounts_tested', 'healthy', 'degraded', 'failed',
                'inconclusive', 'no_result', 'incoming_failures', 'outgoing_failures', 'problems', 'recommended_actions'], escape: '');
            foreach ($rows as $r) {
                fputcsv($out, array_map(self::cell(...), [
                    $r['date'], $r['organization_name'], $r['project_name'], $r['total_accounts'],
                    $r['health']['healthy'], $r['health']['degraded'], $r['health']['failed'],
                    $r['health']['inconclusive'], $r['health']['unknown'], $r['incoming_failures'], $r['outgoing_failures'],
                    implode('; ', array_map(fn ($e) => "{$e['category']} x{$e['count']}", $r['errors'])),
                    implode(' | ', $r['recommended_actions']),
                ]), escape: '');
            }
            fclose($out);
        }, "email-health-{$date}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Stops spreadsheet formula injection: text starting with = + - @ is prefixed with '. */
    private static function cell(mixed $value): string
    {
        $value = (string) $value;

        return $value !== '' && ! is_numeric($value) && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
