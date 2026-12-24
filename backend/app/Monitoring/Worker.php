<?php

namespace App\Monitoring;

use App\Http\Controllers\SettingsController;
use App\Models\DeliveryEvent;
use App\Models\Diagnostic;
use App\Models\EmailAccount;
use App\Models\MonitoringJob;
use App\Models\MonitoringMailbox;
use App\Models\MonitoringResult;
use App\Models\MonitoringRun;
use App\Models\Project;
use App\Monitoring\Net\Endpoint;
use App\Monitoring\Transport\Found;
use App\Monitoring\Transport\MailTransport;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs queued tests within one cron pass (time-boxed, sequential, no daemon).
 *
 * 1. Send phase: claim a batch of jobs and send the test messages
 *    (outgoing: employee SMTP -> monitoring mailbox; incoming: monitoring SMTP -> employee).
 * 2. Check phase: search the receiving mailboxes by IMAP until each message is found or its
 *    deadline passes. Unfinished checks continue in the next pass.
 * 3. Finalize: one result per job, diagnostics for every problem, account state, run totals.
 *
 * SMTP acceptance alone never counts as PASS: only a message found by IMAP does.
 */
final class Worker
{
    /** @var array<int, ?Failure> monitoring mailbox id => failure (null = OK), checked once per pass */
    private array $mailboxHealth = [];

    /** @var array<int, ?MonitoringMailbox> project id => mailbox */
    private array $mailboxes = [];

    private array $settings = [];

    private Closure $sleep;

    public function __construct(
        private readonly MailTransport $transport,
        private readonly Credentials $credentials,
        private readonly Diagnoser $diagnoser,
        ?Closure $sleep = null,
        private readonly int $pollSeconds = 20,
    ) {
        $this->sleep = $sleep ?? fn (int $s) => sleep($s);
    }

    /** Share of a pass spent sending; the rest is for delivery checks (which also continue next pass). */
    public const SEND_SHARE = 0.6;

    /**
     * One full pass: send (in batches, while time allows), then check deliveries.
     *
     * @return array{claimed: int, finalized: int, still_waiting: int}
     */
    public function pass(int $budgetSeconds): array
    {
        $start = microtime(true);
        $deadline = $start + $budgetSeconds;
        $this->resetPass();
        $this->recoverStale();
        [$claimed, $finalized] = $this->sendLoop($start + $budgetSeconds * self::SEND_SHARE);
        $finalized += $this->checkLoop($deadline);

        return [
            'claimed' => $claimed,
            'finalized' => $finalized,
            'still_waiting' => DeliveryEvent::where('delivery_status', 'DELIVERY_PENDING')->count(),
        ];
    }

    /**
     * Sending only, for helper processes started by ehm:tick when more than one connection is
     * allowed. The main process does the delivery checks.
     *
     * @return array{claimed: int, finalized: int}
     */
    public function sendOnly(int $budgetSeconds): array
    {
        $this->resetPass();
        [$claimed, $finalized] = $this->sendLoop(microtime(true) + $budgetSeconds);

        return ['claimed' => $claimed, 'finalized' => $finalized];
    }

    private function resetPass(): void
    {
        $this->settings = SettingsController::monitoringSettings();
        $this->mailboxHealth = [];
        $this->mailboxes = [];
    }

    /** @return array{0: int, 1: int} claimed, finalized */
    private function sendLoop(float $sendDeadline): array
    {
        $claimed = 0;
        $finalized = 0;
        $batch = max(1, (int) $this->settings['batch_size']);
        while (microtime(true) < $sendDeadline) {
            $jobs = $this->claim($batch);
            if (! $jobs) {
                break;
            }
            $claimed += count($jobs);
            foreach ($jobs as $job) {
                if (microtime(true) > $sendDeadline) { // out of time: give it back for the next pass
                    $job->update(['status' => 'QUEUED', 'locked_at' => null, 'locked_by' => null]);
                    $claimed--;

                    continue;
                }
                try {
                    $finalized += $this->sendPhase($job) ? 1 : 0;
                } catch (Throwable $e) {
                    $this->systemFailure($job, $e);
                    $finalized++;
                }
            }
        }

        return [$claimed, $finalized];
    }

    // ------------------------------------------------------------------ claiming

    /**
     * Takes up to $limit queued jobs. Safe with several processes: each job is switched to
     * RUNNING by a conditional update, so only one process ever gets it. With SKIP LOCKED
     * (MySQL 8, MariaDB 10.6+) processes do not even wait for each other.
     *
     * @return MonitoringJob[]
     */
    private function claim(int $limit): array
    {
        $owner = substr(gethostname().':'.getmypid(), 0, 64);

        $jobs = DB::transaction(function () use ($limit, $owner) {
            $candidates = MonitoringJob::where('status', 'QUEUED')->where('available_at', '<=', now())
                ->orderBy('id')->limit($limit)->lock(self::skipLocked() ? 'for update skip locked' : true)->get();
            $jobs = [];
            foreach ($candidates as $job) {
                $won = MonitoringJob::whereKey($job->id)->where('status', 'QUEUED')
                    ->update(['status' => 'RUNNING', 'locked_at' => now(), 'locked_by' => $owner]);
                if ($won === 1) {
                    // Match the row as stored, so later updates (e.g. back to QUEUED) are saved.
                    $jobs[] = $job->forceFill(['status' => 'RUNNING', 'locked_at' => now(), 'locked_by' => $owner])->syncOriginal();
                }
            }

            return $jobs;
        }, attempts: 3); // MySQL may pick this transaction as a deadlock victim: just try again

        // Outside the job transaction, so job rows and run rows are never locked in crossing order.
        if ($jobs) {
            DB::transaction(fn () => MonitoringRun::whereIn('id', array_unique(array_map(fn ($j) => $j->run_id, $jobs)))
                ->where('status', 'QUEUED')->update(['status' => 'RUNNING', 'started_at' => now()]), attempts: 3);
        }

        return $jobs;
    }

    private static ?bool $skipLocked = null;

    public static function skipLocked(): bool
    {
        if (self::$skipLocked === null) {
            $v = (string) (DB::selectOne('SELECT VERSION() AS v')->v ?? '');
            preg_match('/^(\d+)\.(\d+)/', $v, $m);
            $version = (int) ($m[1] ?? 0) * 100 + (int) ($m[2] ?? 0);
            self::$skipLocked = str_contains(strtolower($v), 'mariadb') ? $version >= 1006 : $version >= 800;
        }

        return self::$skipLocked;
    }

    /**
     * Jobs a helper process still held when it ended (it crashed mid-send): queue them again now,
     * instead of waiting the 30 minutes after which recoverStale would.
     *
     * @param  list<string>  $owners  locked_by values of the helpers, all of which have exited
     */
    public function releaseOrphans(array $owners): int
    {
        if (! $owners) {
            return 0;
        }

        return MonitoringJob::where('status', 'RUNNING')->whereIn('locked_by', $owners)
            ->update(['status' => 'QUEUED', 'locked_at' => null, 'locked_by' => null, 'attempts' => DB::raw('attempts + 1')]);
    }

    /** A pass that died (host killed the process) leaves RUNNING jobs behind: queue them again. */
    private function recoverStale(): void
    {
        MonitoringJob::where('status', 'RUNNING')->where('locked_at', '<', now()->subMinutes(30))
            ->update(['status' => 'QUEUED', 'locked_at' => null, 'locked_by' => null, 'attempts' => DB::raw('attempts + 1')]);
    }

    // ------------------------------------------------------------------ send phase

    /** @return bool true when the job was finalized right away */
    private function sendPhase(MonitoringJob $job): bool
    {
        $account = EmailAccount::with('project')->findOrFail($job->email_account_id);
        $directions = $job->job_type === 'full' ? ['outgoing', 'incoming'] : [$job->job_type];
        $mailbox = $this->mailboxFor($account->project_id);

        $mailboxFailure = $mailbox
            ? $this->checkMailbox($mailbox)
            : new Failure('SYSTEM', 'mailbox_config', 'not_configured', response: 'No monitoring mailbox is configured.');
        if ($mailboxFailure) {
            foreach ($directions as $d) {
                $this->failedEvent($job, $account, $d, $mailbox?->email_address ?? '-', $mailboxFailure, 'monitoring');
            }
            $this->finalize($job);

            return true;
        }

        $accepted = false;
        $onlyTransient = true;
        foreach ($directions as $d) {
            $now = CarbonImmutable::now('UTC');
            $testId = TestMessage::newTestId($d, $account->id, $now);
            [$from, $to] = $d === 'outgoing' ? [$account->email_address, $mailbox->email_address] : [$mailbox->email_address, $account->email_address];
            $event = DeliveryEvent::create([
                'project_id' => $account->project_id, 'email_account_id' => $account->id, 'run_id' => $job->run_id, 'job_id' => $job->id,
                'test_id' => $testId, 'direction' => $d, 'sender' => $from, 'recipient' => $to, 'delivery_status' => 'QUEUED',
            ]);
            try {
                if ($d === 'outgoing') {
                    $smtp = $this->accountEndpoint($account, 'smtp');
                } else {
                    $this->accountEndpoint($account, 'imap'); // must be able to look for it before sending
                    $smtp = $this->mailboxEndpoint($mailbox, 'smtp');
                }
                $raw = TestMessage::build($testId, $from, $to, $d, $now);
                $sent = $this->transport->send($smtp, $from, $to, $raw);
                if ($d === 'outgoing' && $account->save_sent_copy) {
                    $this->saveSentCopy($account, $raw, $testId);
                }
                $event->update([
                    'delivery_status' => 'DELIVERY_PENDING', 'message_id' => '<'.strtolower($testId).'@'.substr(strrchr($from, '@'), 1).'>',
                    'smtp_response_code' => substr($sent->code, 0, 3), 'enhanced_status_code' => $sent->enhanced,
                    'smtp_accepted_at' => $sent->acceptedAt, 'deadline_at' => $sent->acceptedAt->addSeconds($account->delivery_timeout_s),
                ]);
                $accepted = true;
            } catch (MailFailure $x) {
                $f = $x->failure->withRetryCount((int) $job->attempts);
                // Incoming: our server failing is our problem; the employee's server refusing the
                // recipient (5xx at RCPT/DATA, or a full mailbox even with a 4xx) is the employee's.
                $refused = in_array($f->stage, ['rcpt_to', 'data'], true);
                $full = $refused && Diagnoser::isMailboxFull($f);
                $side = $d === 'outgoing' || $f->kind === 'missing_password' || $f->kind === 'decrypt_failed'
                    || $full || ($refused && (int) $f->code >= 500) ? 'employee' : 'monitoring';
                if ($f->kind === 'decrypt_failed') {
                    $side = 'monitoring';
                }
                $this->recordFailure($event, $d, $f, $side);
                // A full mailbox does not empty itself within minutes: report it now, no quick retry.
                $onlyTransient = $onlyTransient && $f->transient && ! $full;
            }
        }

        // Nothing went out and every error was temporary: try the whole job again later.
        $maxRetries = (int) $this->settings['max_retries'];
        if (! $accepted && $onlyTransient && $job->attempts < $maxRetries) {
            DeliveryEvent::where('job_id', $job->id)->where('delivery_status', '!=', 'DELIVERY_PENDING')
                ->update(['error_summary' => DB::raw("LEFT(CONCAT(COALESCE(error_summary, ''), ' Retrying later.'), 500)")]);
            $job->update(['status' => 'QUEUED', 'attempts' => $job->attempts + 1, 'available_at' => now()->addSeconds((int) config('ehm.engine.retry_backoff_seconds', 300)), 'locked_at' => null, 'locked_by' => null]);

            return false;
        }
        if ($accepted) {
            $job->update(['status' => 'AWAITING']);

            return false;
        }
        $this->finalize($job);

        return true;
    }

    /** Opt-in copy in the account's Sent folder. Best effort: it never changes the test result. */
    private function saveSentCopy(EmailAccount $account, string $raw, string $testId): void
    {
        try {
            $this->transport->saveSentCopy($this->accountEndpoint($account, 'imap'), $raw);
        } catch (Throwable $e) {
            Log::warning('Could not save the test message in the Sent folder', [
                'email_account_id' => $account->id, 'test_id' => $testId,
                'reason' => $e instanceof MailFailure ? $e->failure->kind.' '.$e->failure->stage : class_basename($e),
            ]);
        }
    }

    // ------------------------------------------------------------------ check phase

    private function checkLoop(float $deadline): int
    {
        $finalized = 0;
        $first = true;
        while (true) {
            $pending = DeliveryEvent::with('emailAccount')->where('delivery_status', 'DELIVERY_PENDING')->get();
            // Once per pass, also look for late arrivals of recent DELAYED messages (history only).
            // At most every late_check_minutes per message, however often cron runs: each check is
            // a mailbox login, and logging in every minute can get the server to block us.
            $late = $first ? DeliveryEvent::with('emailAccount')->where('delivery_status', 'DELAYED')
                ->where('deadline_at', '>', now()->subHours((int) config('ehm.engine.late_arrival_hours', 24)))->whereNull('delivered_at')
                ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<=', now()->subMinutes((int) config('ehm.engine.late_check_minutes', 15))))
                ->limit(200)->get() : collect();
            $first = false;
            if ($pending->isEmpty() && $late->isEmpty()) {
                break;
            }
            $this->checkEvents($pending->concat($late));

            foreach (MonitoringJob::where('status', 'AWAITING')->get() as $job) {
                if (! DeliveryEvent::where('job_id', $job->id)->where('delivery_status', 'DELIVERY_PENDING')->exists()) {
                    try {
                        $this->finalize($job);
                    } catch (Throwable $e) {
                        $this->systemFailure($job, $e);
                    }
                    $finalized++;
                }
            }

            if (! DeliveryEvent::where('delivery_status', 'DELIVERY_PENDING')->exists()) {
                break;
            }
            $wait = (int) min($this->pollSeconds, $deadline - microtime(true));
            if ($wait <= 0) {
                break; // the next pass continues
            }
            ($this->sleep)($wait);
        }

        return $finalized;
    }

    /** @param Collection<int, DeliveryEvent> $events */
    private function checkEvents(Collection $events): void
    {
        // Outgoing tests and incoming bounces live in the monitoring mailbox: one session each.
        foreach ($events->groupBy(fn (DeliveryEvent $e) => $this->mailboxFor($e->project_id)?->id ?? 0) as $mailboxId => $group) {
            $mailbox = $mailboxId ? MonitoringMailbox::find($mailboxId) : null;
            if (! $mailbox) { // removed after the test was sent: nothing can be checked
                $gone = new Failure('SYSTEM', 'mailbox_config', 'not_configured', response: 'No monitoring mailbox is configured.');
                foreach ($group->where('direction', 'outgoing') as $event) {
                    $this->checkFailed($event, $gone, 'monitoring');
                }

                continue;
            }
            try {
                $session = $this->transport->openMailbox($this->mailboxEndpoint($mailbox, 'imap'), writable: true);
            } catch (MailFailure $x) {
                foreach ($group->where('direction', 'outgoing') as $event) {
                    $this->checkFailed($event, $x->failure, 'monitoring');
                }

                continue;
            }
            try {
                foreach ($group as $event) {
                    try {
                        if ($event->direction === 'outgoing') {
                            $found = $session->findTestMessage($event->test_id);
                            $found ? $this->delivered($event, $found) : $this->notYet($event);
                        } elseif ($event->delivery_status === 'DELIVERY_PENDING' && ($bounce = $session->findBounce($event->test_id))) {
                            $f = new Failure('SMTP', 'bounce', 'bounced', $bounce->code, $bounce->enhanced, $bounce->text);
                            $event->update(['delivery_status' => 'BOUNCED', 'smtp_response_code' => $bounce->code, 'enhanced_status_code' => $bounce->enhanced,
                                'error_summary' => $this->summary($f, 'incoming', 'employee'), 'failure' => $f->toArray() + ['side' => 'employee'], 'last_checked_at' => now()]);
                        }
                    } catch (MailFailure $x) {
                        if ($event->direction === 'outgoing') {
                            $this->checkFailed($event, $x->failure, 'monitoring');
                        } else {
                            Log::warning('Could not look for a bounce', ['test_id' => $event->test_id, 'reason' => $x->failure->kind.' '.$x->failure->stage]);
                        }
                    }
                }
                if (! config('ehm.engine.keep_test_messages', true)) {
                    $session->cleanUp(); // our own test messages and bounces only
                }
            } catch (MailFailure) {
                // cleanup is best effort
            } finally {
                $session->close();
            }
        }

        // Incoming tests: each employee mailbox, read-only.
        foreach ($events->where('direction', 'incoming')->groupBy('email_account_id') as $group) {
            $group = $group->filter(fn (DeliveryEvent $e) => in_array($e->delivery_status, ['DELIVERY_PENDING', 'DELAYED'], true));
            if ($group->isEmpty()) {
                continue;
            }
            $account = $group->first()->emailAccount;
            try {
                $session = $this->transport->openMailbox($this->accountEndpoint($account, 'imap'), writable: false);
            } catch (MailFailure $x) {
                foreach ($group as $event) {
                    $this->checkFailed($event, $x->failure, 'employee');
                }

                continue;
            }
            try {
                foreach ($group as $event) {
                    try {
                        $found = $session->findTestMessage($event->test_id);
                        $found ? $this->delivered($event, $found) : $this->notYet($event);
                    } catch (MailFailure $x) {
                        $this->checkFailed($event, $x->failure, 'employee');
                    }
                }
            } finally {
                $session->close();
            }
        }
    }

    private function delivered(DeliveryEvent $event, Found $found): void
    {
        $late = $event->delivery_status === 'DELAYED';
        $accepted = CarbonImmutable::parse($event->smtp_accepted_at ?? now());
        // Server clocks differ a little: never report arrival before acceptance.
        $at = ($found->receivedAt ?? CarbonImmutable::now('UTC'))->max($accepted);
        $notes = array_filter([
            $found->junk ? "Delivered to the spam folder ({$found->folder})." : null,
            $late ? 'Arrived late, after the result was recorded.' : null,
        ]);
        $event->update([
            'delivery_status' => 'DELIVERED', 'delivered_at' => $at, 'last_checked_at' => now(),
            'delivery_seconds' => round(max(0, $at->getTimestamp() - $accepted->getTimestamp()), 1),
            'error_summary' => $notes ? implode(' ', $notes) : null,
            'failure' => $late ? $event->failure : null,
        ]);
    }

    private function notYet(DeliveryEvent $event): void
    {
        if ($event->delivery_status !== 'DELIVERY_PENDING') {
            return; // a late check that found nothing: leave the history as it is
        }
        if ($event->deadline_at && now()->greaterThan($event->deadline_at)) {
            $minutes = (int) round($event->emailAccount->delivery_timeout_s / 60);
            $f = new Failure('IMAP', 'delivery_wait', 'not_delivered', response: "Not found after {$minutes} minutes.");
            $event->update(['delivery_status' => 'DELAYED', 'last_checked_at' => now(),
                'error_summary' => "Accepted by the server but not found in the mailbox after {$minutes} minutes.",
                'failure' => $f->toArray() + ['side' => 'employee']]);
        } else {
            $event->update(['last_checked_at' => now()]);
        }
    }

    /** IMAP could not be checked. Temporary problems wait for the deadline; others decide now. */
    private function checkFailed(DeliveryEvent $event, Failure $f, string $side): void
    {
        if ($event->delivery_status !== 'DELIVERY_PENDING') {
            return;
        }
        if ($f->transient && $event->deadline_at && now()->lessThanOrEqualTo($event->deadline_at)) {
            $event->update(['last_checked_at' => now(), 'failure' => $f->toArray() + ['side' => $side]]);

            return;
        }
        $event->update(['delivery_status' => 'INCONCLUSIVE', 'last_checked_at' => now(),
            'error_summary' => $this->summary($f, $event->direction, $side), 'failure' => $f->toArray() + ['side' => $side]]);
    }

    // ------------------------------------------------------------------ finalize

    private function finalize(MonitoringJob $job): void
    {
        $final = null;
        DB::transaction(function () use ($job, &$final) {
            // Run row first: inserting results takes a shared lock on it (foreign key), and two
            // processes upgrading that to the lock refreshRun needs would deadlock. Taking it up
            // front puts every finalize of a run in one queue.
            MonitoringRun::whereKey($job->run_id)->lockForUpdate()->value('id');
            $account = EmailAccount::lockForUpdate()->findOrFail($job->email_account_id);
            $directions = $job->job_type === 'full' ? ['outgoing', 'incoming'] : [$job->job_type];
            $latest = DeliveryEvent::where('job_id', $job->id)->orderBy('id')->get()->keyBy('direction');
            $now = now();

            $status = ['incoming' => $account->incoming_status, 'outgoing' => $account->outgoing_status];
            $diagnosticIds = ['incoming' => null, 'outgoing' => null];
            $ms = ['incoming' => null, 'outgoing' => null];
            foreach ($directions as $d) {
                $event = $latest[$d] ?? null;
                $failure = $event?->failure;
                $side = $failure['side'] ?? 'employee';
                $status[$d] = match ($event?->delivery_status) {
                    'DELIVERED' => 'PASS',
                    'DELAYED' => 'DELAYED',
                    'BOUNCED' => 'FAILED',
                    'FAILED', 'INCONCLUSIVE' => $side === 'monitoring' ? 'INCONCLUSIVE'
                        : (($failure['kind'] ?? '') === 'missing_password' ? 'NOT_CONFIGURED' : 'FAILED'),
                    default => 'INCONCLUSIVE',
                };
                $ms[$d] = $event?->delivery_seconds !== null ? (int) ($event->delivery_seconds * 1000) : null;
                if ($status[$d] !== 'PASS') {
                    $f = $failure ? Failure::fromArray($failure) : new Failure('SYSTEM', 'delivery_wait', 'unknown');
                    $diagnosticIds[$d] = Diagnostic::create($this->diagnoser->diagnose($f, $d, $side) + [
                        'project_id' => $account->project_id, 'email_account_id' => $account->id,
                        'monitoring_run_id' => $job->run_id, 'test_id' => $event?->test_id,
                    ])->id;
                }
            }
            $overall = Status::overall($status['incoming'], $status['outgoing']);

            MonitoringResult::updateOrCreate(['run_id' => $job->run_id, 'email_account_id' => $account->id], [
                'project_id' => $account->project_id,
                'incoming_status' => $status['incoming'], 'outgoing_status' => $status['outgoing'], 'overall_status' => $overall,
                'incoming_response_ms' => $ms['incoming'], 'outgoing_response_ms' => $ms['outgoing'],
                'incoming_diagnostic_id' => $diagnosticIds['incoming'], 'outgoing_diagnostic_id' => $diagnosticIds['outgoing'],
                'tested_at' => $now,
            ]);

            // The account shows its newest result; an older job finishing late never overwrites it.
            if ($account->last_checked_at === null || $account->last_checked_at->lessThanOrEqualTo($now)) {
                $account->fill(['incoming_status' => $status['incoming'], 'outgoing_status' => $status['outgoing'],
                    'overall_status' => $overall, 'last_checked_at' => $now]);
                foreach ($directions as $d) {
                    if ($status[$d] === 'PASS') {
                        $account->{"last_successful_{$d}_at"} = $now;
                    }
                }
                $account->save();
            }

            // A query, not $job->update(): if this transaction is retried after a deadlock, the
            // model already looks saved and Eloquent would silently skip the write.
            $final = ['status' => $job->status === 'FAILED' ? 'FAILED' : 'DONE', 'active_account_id' => null, 'locked_at' => null, 'locked_by' => null];
            MonitoringJob::whereKey($job->id)->update($final);
            $this->refreshRun($job->run_id);
        }, attempts: 3);
        $job->forceFill($final ?? [])->syncOriginal();
    }

    private function refreshRun(int $runId): void
    {
        $run = MonitoringRun::lockForUpdate()->findOrFail($runId);
        $jobs = MonitoringJob::where('run_id', $runId)->pluck('status');
        $results = MonitoringResult::where('run_id', $runId)->pluck('overall_status');
        $pending = $jobs->filter(fn ($s) => ! in_array($s, ['DONE', 'FAILED', 'CANCELLED'], true))->count();
        $run->fill([
            'total_accounts' => $jobs->count(),
            'passed_accounts' => $results->filter(fn ($s) => $s === 'HEALTHY')->count(),
            'failed_accounts' => $results->filter(fn ($s) => in_array($s, ['FAILED', 'DEGRADED'], true))->count(),
            'inconclusive_accounts' => $results->filter(fn ($s) => $s === 'INCONCLUSIVE')->count(),
            'pending_accounts' => $pending,
        ]);
        if ($pending === 0) {
            $run->fill(['status' => $jobs->contains('FAILED') ? 'PARTIAL' : 'COMPLETED', 'completed_at' => now(), 'active_project_id' => null]);
            Project::whereKey($run->project_id)->update(['last_run_at' => now()]);
        }
        $run->save();
    }

    /** A bug or unexpected error: record it as our problem, never as the employee's. */
    private function systemFailure(MonitoringJob $job, Throwable $e): void
    {
        // Exception class and message only: our exceptions never carry credentials.
        Log::error('Monitoring job failed', ['job_id' => $job->id, 'exception' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 300)]);
        $f = new Failure('SYSTEM', 'worker', 'internal_error', response: 'Internal error in the monitoring engine ('.class_basename($e).').');
        $account = EmailAccount::find($job->email_account_id);
        $directions = $job->job_type === 'full' ? ['outgoing', 'incoming'] : [$job->job_type];
        foreach ($directions as $d) {
            $open = DeliveryEvent::where('job_id', $job->id)->where('direction', $d)->latest('id')->first();
            if ($open && in_array($open->delivery_status, ['QUEUED', 'DELIVERY_PENDING'], true)) {
                $open->update(['delivery_status' => 'INCONCLUSIVE', 'failure' => $f->toArray() + ['side' => 'monitoring'], 'error_summary' => $f->response]);
            } elseif (! $open && $account) {
                $this->failedEvent($job, $account, $d, '-', $f, 'monitoring');
            }
        }
        $job->status = 'FAILED';
        MonitoringJob::whereKey($job->id)->update(['status' => 'FAILED']);
        try {
            $this->finalize($job);
        } catch (Throwable $again) {
            Log::error('Monitoring job could not be finalized', ['job_id' => $job->id, 'exception' => $again::class]);
            MonitoringJob::whereKey($job->id)->update(['active_account_id' => null]); // never leave the account blocked
        }
    }

    // ------------------------------------------------------------------ helpers

    private function failedEvent(MonitoringJob $job, EmailAccount $account, string $direction, string $mailboxAddress, Failure $f, string $side): void
    {
        [$from, $to] = $direction === 'outgoing' ? [$account->email_address, $mailboxAddress] : [$mailboxAddress, $account->email_address];
        $event = DeliveryEvent::create([
            'project_id' => $account->project_id, 'email_account_id' => $account->id, 'run_id' => $job->run_id, 'job_id' => $job->id,
            'test_id' => TestMessage::newTestId($direction, $account->id, CarbonImmutable::now('UTC')), 'direction' => $direction,
            'sender' => $from, 'recipient' => $to, 'delivery_status' => 'QUEUED',
        ]);
        $this->recordFailure($event, $direction, $f, $side);
    }

    private function recordFailure(DeliveryEvent $event, string $direction, Failure $f, string $side): void
    {
        $event->update([
            'delivery_status' => $side === 'monitoring' ? 'INCONCLUSIVE' : 'FAILED',
            'smtp_response_code' => $f->protocol === 'SMTP' ? $f->code : null,
            'enhanced_status_code' => $f->enhanced,
            'error_summary' => $this->summary($f, $direction, $side),
            'failure' => $f->toArray() + ['side' => $side],
        ]);
    }

    private function summary(Failure $f, string $direction, string $side): string
    {
        return mb_substr($this->diagnoser->diagnose($f, $direction, $side)['explanation'], 0, 500);
    }

    private function mailboxFor(int $projectId): ?MonitoringMailbox
    {
        if (! array_key_exists($projectId, $this->mailboxes)) {
            $this->mailboxes[$projectId] = MonitoringMailbox::where('project_id', $projectId)->first()
                ?? MonitoringMailbox::whereNull('project_id')->first();
        }

        return $this->mailboxes[$projectId];
    }

    /** Logs in to the monitoring mailbox once per pass. Its status is shown in Settings. */
    private function checkMailbox(MonitoringMailbox $mailbox): ?Failure
    {
        if (! array_key_exists($mailbox->id, $this->mailboxHealth)) {
            $this->mailboxHealth[$mailbox->id] = MailboxProbe::check($this->transport, $this->credentials, $this->diagnoser, $mailbox, $this->timeout());
        }

        return $this->mailboxHealth[$mailbox->id];
    }

    private function timeout(): int
    {
        return (int) ($this->settings['connection_timeout_s'] ?? 20) ?: 20;
    }

    /** @throws MailFailure */
    private function mailboxEndpoint(MonitoringMailbox $m, string $p): Endpoint
    {
        return $this->credentials->forMailbox($m, $p, $this->timeout());
    }

    /** @throws MailFailure */
    private function accountEndpoint(EmailAccount $a, string $p): Endpoint
    {
        return $this->credentials->forAccount($a, $p);
    }
}
