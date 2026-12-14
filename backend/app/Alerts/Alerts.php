<?php

namespace App\Alerts;

use App\Models\AppSetting;
use App\Models\Diagnostic;
use App\Models\EmailAccount;
use App\Models\Incident;
use App\Models\MonitoringMailbox;
use App\Models\MonitoringResult;
use App\Models\Project;
use App\Models\User;
use App\Support\Providers;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Turns monitoring results into incidents and emails. Deduplication: one open incident per
 * problem (unique open_key). An alert goes out when the incident opens, a RECOVERED email when it
 * clears; nothing in between, however many runs see the same problem.
 *
 * Rules:
 * - Direction FAILED opens an incident at once. DELAYED opens one only when the previous result
 *   for that direction was also DELAYED or FAILED (one slow message is not an outage).
 * - PASS resolves it. INCONCLUSIVE and NOT_CONFIGURED change nothing: the platform could not
 *   tell, so it neither blames the employee nor declares recovery.
 * - Three or more accounts of one provider in a project, at least half of them failing:
 *   PROVIDER_FAILURES.
 * - A failing monitoring mailbox: MONITORING_INFRASTRUCTURE, to super admins (and the project's
 *   recipients for a project-specific mailbox).
 */
final class Alerts
{
    private const LEVELS = ['LOW' => 0, 'MEDIUM' => 1, 'HIGH' => 2, 'CRITICAL' => 3];

    private int $opened = 0;

    private int $resolved = 0;

    public function __construct(private readonly AlertMailer $mailer) {}

    /** @return array{incidents_opened: int, incidents_resolved: int, emails_sent: int} */
    public function afterPass(): array
    {
        $this->mailer->sendPending();
        $projects = $this->processNewResults();
        foreach ($projects as $projectId) {
            $this->checkProviders($projectId);
        }
        $this->checkMonitoringMailboxes();
        (new DailyReport($this->mailer))->sendDue();

        return ['incidents_opened' => $this->opened, 'incidents_resolved' => $this->resolved, 'emails_sent' => $this->mailer->sentCount()];
    }

    /** @return int[] projects that had new results */
    private function processNewResults(): array
    {
        $cursor = AppSetting::find('alerts')?->value['last_result_id'] ?? null;
        if ($cursor === null) {
            // First run: start from now. Old history never triggers alerts.
            $this->saveCursor((int) MonitoringResult::max('id'));

            return [];
        }
        $results = MonitoringResult::with('emailAccount.project')->where('id', '>', $cursor)->orderBy('id')->limit(500)->get();
        foreach ($results as $result) {
            if ($result->emailAccount) {
                $this->evaluate($result);
            }
            $cursor = $result->id;
        }
        $this->saveCursor($cursor);

        return $results->pluck('project_id')->unique()->values()->all();
    }

    private function saveCursor(int $id): void
    {
        AppSetting::updateOrCreate(['key' => 'alerts'], ['value' => ['last_result_id' => $id]]);
    }

    private function evaluate(MonitoringResult $result): void
    {
        $account = $result->emailAccount;
        $previous = MonitoringResult::where('email_account_id', $account->id)->where('id', '<', $result->id)->orderByDesc('id')->first();
        foreach (['incoming', 'outgoing'] as $d) {
            $status = $result->{"{$d}_status"};
            $key = "account:{$account->id}:{$d}";
            if ($status === 'PASS') {
                $this->resolve($key, $account->project, "{$account->email_address} can ".($d === 'incoming' ? 'receive' : 'send').' email again.');

                continue;
            }
            $failing = $status === 'FAILED'
                || ($status === 'DELAYED' && in_array($previous?->{"{$d}_status"}, ['DELAYED', 'FAILED'], true));
            if (! $failing) {
                continue;
            }
            $diag = $result->{"{$d}_diagnostic_id"} ? Diagnostic::find($result->{"{$d}_diagnostic_id"}) : null;
            $auth = $diag?->category === 'AUTHENTICATION_FAILURE';
            $what = $d === 'incoming' ? 'cannot receive email' : 'cannot send email';
            $this->open([
                'project' => $account->project, 'email_account_id' => $account->id, 'key' => $key,
                'type' => $auth ? 'CREDENTIALS_REJECTED' : strtoupper($d).'_FAILED',
                'matches' => array_filter(['ACCOUNT_FAILED', strtoupper($d).'_FAILED', $auth ? 'CREDENTIALS_REJECTED' : null]),
                'severity' => $diag?->severity ?? 'HIGH',
                'summary' => "{$account->email_address} {$what}".($status === 'DELAYED' ? ' (messages keep arriving late or not at all)' : ''),
                'subject' => "[Email Health] {$account->email_address} {$what}",
                'body' => $this->accountBody($account, $d, $status, $diag),
            ]);
        }
    }

    private function checkProviders(int $projectId): void
    {
        $project = Project::find($projectId);
        if (! $project) {
            return;
        }
        $accounts = EmailAccount::where('project_id', $projectId)->where('is_active', true)->get(['id', 'provider', 'overall_status']);
        foreach ($accounts->groupBy('provider') as $provider => $group) {
            $failing = $group->whereIn('overall_status', ['FAILED', 'DEGRADED'])->count();
            $key = "provider:{$projectId}:{$provider}";
            $label = Providers::LABELS[$provider] ?? $provider;
            if ($group->count() >= 3 && $failing >= 3 && $failing * 2 >= $group->count()) {
                $this->open([
                    'project' => $project, 'key' => $key, 'type' => 'PROVIDER_FAILURES', 'matches' => ['PROVIDER_FAILURES'],
                    'severity' => 'HIGH',
                    'summary' => "{$failing} of {$group->count()} {$label} accounts in {$project->name} are failing",
                    'subject' => "[Email Health] {$label}: {$failing} of {$group->count()} accounts failing in {$project->name}",
                    'body' => "{$failing} of the {$group->count()} active {$label} accounts in project \"{$project->name}\" are failing at the same time.\n\n"
                        .'When many accounts on one provider fail together, the cause is usually the provider or a shared setting '
                        ."(server name, DNS, a changed security policy), not the individual mailboxes.\n\n"
                        .'Open the project: '.self::link("/projects/{$projectId}")."\n",
                ]);
            } else {
                $this->resolve($key, $project, "{$label} accounts in {$project->name} are working again.");
            }
        }
    }

    private function checkMonitoringMailboxes(): void
    {
        foreach (MonitoringMailbox::all() as $box) {
            $key = "mailbox:{$box->id}";
            $project = $box->project_id ? Project::find($box->project_id) : null;
            if ($box->status === 'FAILING') {
                $this->open([
                    'project' => $project, 'monitoring_mailbox_id' => $box->id, 'key' => $key, 'type' => 'MONITORING_INFRASTRUCTURE',
                    'matches' => ['MONITORING_INFRASTRUCTURE'], 'severity' => 'CRITICAL', 'platform' => true,
                    'summary' => "Monitoring mailbox {$box->email_address} is not working",
                    'subject' => "[Email Health] Monitoring mailbox {$box->email_address} is not working",
                    'body' => "The platform's own monitoring mailbox {$box->email_address} failed its login check, so delivery "
                        ."tests cannot run. Results are INCONCLUSIVE until it is fixed; no employee is blamed.\n\n"
                        .'Reason: '.($box->last_error ?? 'see Settings')."\n\n"
                        .'Fix it under Settings and run the connection test: '.self::link('/settings')."\n",
                ]);
            } elseif ($box->status === 'OK') {
                $this->resolve($key, $project, "Monitoring mailbox {$box->email_address} is working again.", platform: true);
            }
        }
    }

    // ------------------------------------------------------------------ incidents

    private function open(array $i): void
    {
        $now = now();
        $existing = Incident::where('open_key', $i['key'])->first();
        if ($existing) {
            $existing->update(['last_seen_at' => $now]); // same problem, still there: no new email

            return;
        }
        try {
            $incident = Incident::create([
                'project_id' => $i['project']?->id, 'email_account_id' => $i['email_account_id'] ?? null,
                'monitoring_mailbox_id' => $i['monitoring_mailbox_id'] ?? null,
                'incident_key' => $i['key'], 'open_key' => $i['key'], 'type' => $i['type'], 'severity' => $i['severity'],
                'summary' => mb_substr($i['summary'], 0, 500), 'opened_at' => $now, 'last_seen_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            return; // opened at the same moment by another process
        }
        $this->opened++;
        [$recipients, $reason] = $this->recipients($i['project'], $i['matches'], $i['severity'], $i['platform'] ?? false);
        if ($recipients) {
            $this->mailer->send($i['project']?->id, $recipients, $i['type'], $i['key'], $i['subject'], $i['body']);
            $incident->update(['notified' => true]);
        } else {
            $this->mailer->suppress($i['project']?->id, $i['type'], $i['key'], $i['subject'], $reason);
        }
    }

    private function resolve(string $key, ?Project $project, string $message, bool $platform = false): void
    {
        $incident = Incident::where('open_key', $key)->first();
        if (! $incident) {
            return;
        }
        $incident->update(['open_key' => null, 'resolved_at' => now()]);
        $this->resolved++;
        if (! $incident->notified) {
            return; // nobody was told it broke, so nobody needs to hear it is fixed
        }
        [$recipients] = $this->recipients($project, ['RECOVERED'], $incident->severity, $platform);
        if ($recipients) {
            $since = $incident->opened_at->diffForHumans(now(), ['syntax' => 1, 'parts' => 2]);
            $this->mailer->send($project?->id, $recipients, 'RECOVERED', $key, "[Email Health] Recovered: {$incident->summary}",
                "{$message}\n\nThe problem \"{$incident->summary}\" started {$since} and is now resolved.\n\n".self::link('/notifications')."\n");
        }
    }

    /** @return array{0: string[], 1: string} recipients, or none and the reason */
    private function recipients(?Project $project, array $matches, string $severity, bool $platform): array
    {
        $to = [];
        $reason = 'No recipients are set up for this project.';
        if ($project) {
            $s = NotificationSettings::forProject($project->id);
            if (! $s['enabled']) {
                $reason = 'Notifications are turned off for this project.';
            } elseif (! array_intersect($matches, $s['types'])) {
                $reason = 'This notification type is turned off for this project.';
            } elseif (self::LEVELS[$severity] < self::LEVELS[$s['min_severity']]) {
                $reason = "Severity {$severity} is below the project's minimum ({$s['min_severity']}).";
            } else {
                $to = $s['recipients'];
            }
        }
        if ($platform) {
            $to = array_merge($to, User::where('is_super_admin', true)->where('status', 'active')->pluck('email')->all());
            $reason = 'No active super admin to notify.';
        }

        return [array_values(array_unique(array_map('strtolower', $to))), $reason];
    }

    private function accountBody(EmailAccount $account, string $direction, string $status, ?Diagnostic $d): string
    {
        $lines = [
            "Account:   {$account->email_address}",
            "Project:   {$account->project->name}",
            'Direction: '.($direction === 'incoming' ? 'receiving (incoming)' : 'sending (outgoing)').", status {$status}",
            '',
        ];
        if ($d) {
            $lines[] = 'What happened: '.$d->explanation;
            $lines[] = '';
            $lines[] = 'What to do: '.$d->recommended_action;
            $code = trim(($d->technical['smtp_response_code'] ?? '').' '.($d->technical['enhanced_status_code'] ?? ''));
            if ($code !== '') {
                $lines[] = '';
                $lines[] = "Server code: {$code}";
            }
        }
        $lines[] = '';
        $lines[] = 'Details: '.self::link("/email-accounts/{$account->id}");
        $lines[] = '';
        $lines[] = 'You get one email when a problem starts and one when it is fixed, not one per test.';

        return implode("\n", $lines)."\n";
    }

    public static function link(string $path): string
    {
        return config('ehm.frontend_url').$path;
    }
}
