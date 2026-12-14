<?php

namespace App\Alerts;

use App\Http\Controllers\ReportController;
use App\Models\Diagnostic;
use App\Models\Incident;
use App\Models\MonitoringResult;
use App\Models\MonitoringRun;
use App\Models\NotificationLog;
use App\Models\Project;

/**
 * One report email per project and day, sent once that day's scheduled run has finished, with
 * every account's result as a CSV attachment.
 */
final class DailyReport
{
    public function __construct(private readonly AlertMailer $mailer) {}

    public function sendDue(): void
    {
        $runs = MonitoringRun::with('project')->where('run_type', 'scheduled')->whereIn('status', ['COMPLETED', 'PARTIAL'])
            ->where('completed_at', '>', now()->subDay())->orderBy('id')->get();
        foreach ($runs as $run) {
            $project = $run->project;
            if (! $project) {
                continue;
            }
            $date = $run->completed_at->setTimezone($project->timezone)->format('Y-m-d');
            $key = "daily:{$project->id}:{$date}";
            if (NotificationLog::where('incident_key', $key)->exists()) {
                continue; // already sent (or suppressed) today
            }
            $subject = "[Email Health] Daily report {$date}: {$project->name}";
            $s = NotificationSettings::forProject($project->id);
            if (! $s['enabled'] || ! $s['daily_report'] || ! $s['recipients']) {
                $this->mailer->suppress($project->id, 'DAILY_REPORT', $key, $subject,
                    ! $s['recipients'] ? 'No recipients are set up for this project.' : 'The daily report is turned off for this project.');

                continue;
            }
            [$body, $csv] = $this->build($project, $run, $date);
            $this->mailer->send($project->id, $s['recipients'], 'DAILY_REPORT', $key, $subject, $body,
                ['name' => "email-health-{$project->id}-{$date}.csv", 'data' => $csv]);
        }
    }

    /** @return array{0: string, 1: string} body, CSV */
    public function build(Project $project, MonitoringRun $run, string $date): array
    {
        $project->loadMissing('organization');
        $row = (new ReportController)->row($project, $date);
        $results = MonitoringResult::with('emailAccount.employee')->where('run_id', $run->id)->get();
        $diagnostics = Diagnostic::whereIn('id', $results->pluck('incoming_diagnostic_id')->merge($results->pluck('outgoing_diagnostic_id'))->filter())
            ->get()->keyBy('id');
        $h = $row['health'];

        $lines = [
            "Daily email health report for {$project->name}, {$date} ({$project->timezone})",
            '',
            "Accounts tested: {$results->count()}",
            "  Healthy:      {$h['healthy']}",
            "  Degraded:     {$h['degraded']}",
            "  Failed:       {$h['failed']}",
            "  Inconclusive: {$h['inconclusive']}",
            '',
        ];
        $problems = $results->where('overall_status', '!=', 'HEALTHY')->sortBy(fn ($r) => $r->emailAccount->email_address);
        if ($problems->isNotEmpty()) {
            $lines[] = 'Accounts that need attention:';
            foreach ($problems as $r) {
                $reason = collect([$r->outgoing_diagnostic_id, $r->incoming_diagnostic_id])->filter()
                    ->map(fn ($id) => $diagnostics->get($id)?->category)->filter()->unique()->implode(', ');
                $lines[] = "  - {$r->emailAccount->email_address}: {$r->overall_status} (in {$r->incoming_status}, out {$r->outgoing_status})".($reason ? " - {$reason}" : '');
            }
            $lines[] = '';
        } else {
            $lines[] = 'Every tested account can send and receive email.';
            $lines[] = '';
        }
        if ($row['recommended_actions']) {
            $lines[] = 'Recommended actions:';
            foreach ($row['recommended_actions'] as $a) {
                $lines[] = "  - {$a}";
            }
            $lines[] = '';
        }
        $open = Incident::where('project_id', $project->id)->whereNotNull('open_key')->count();
        $lines[] = "Open problems: {$open}";
        $lines[] = 'Full report: '.Alerts::link("/reports?date={$date}&project_id={$project->id}");
        $lines[] = 'Every account\'s result is attached as a CSV file.';

        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['email_address', 'employee', 'provider', 'incoming', 'outgoing', 'overall', 'incoming_problem', 'outgoing_problem', 'tested_at_utc'], escape: '');
        foreach ($results->sortBy(fn ($r) => $r->emailAccount->email_address) as $r) {
            fputcsv($out, array_map(ReportController::cell(...), [
                $r->emailAccount->email_address, $r->emailAccount->employee?->full_name, $r->emailAccount->provider,
                $r->incoming_status, $r->outgoing_status, $r->overall_status,
                $diagnostics->get($r->incoming_diagnostic_id)?->category,
                $diagnostics->get($r->outgoing_diagnostic_id)?->category,
                $r->tested_at?->utc()->format('Y-m-d H:i:s'),
            ]), escape: '');
        }
        rewind($out);
        $csv = "\u{FEFF}".stream_get_contents($out); // BOM so Excel reads UTF-8

        return [implode("\n", $lines)."\n", $csv];
    }
}
