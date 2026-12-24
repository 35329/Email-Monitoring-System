<?php

namespace Tests\Feature;

use App\Http\Controllers\SettingsController;
use App\Models\AppSetting;
use App\Models\DeliveryEvent;
use App\Models\Diagnostic;
use App\Models\EmailAccount;
use App\Models\MonitoringJob;
use App\Models\MonitoringMailbox;
use App\Models\MonitoringResult;
use App\Models\MonitoringRun;
use App\Models\Project;
use App\Monitoring\Credentials;
use App\Monitoring\Diagnoser;
use App\Monitoring\Failure;
use App\Monitoring\Helpers;
use App\Monitoring\TestQueue;
use App\Monitoring\Tick;
use App\Monitoring\Transport\MailTransport;
use App\Monitoring\Worker;
use App\Support\CredentialCipher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\FakeMailTransport;
use Tests\TestCase;

/** The whole engine against an in-memory mail world. No network, no real email. */
class MonitoringEngineTest extends TestCase
{
    private FakeMailTransport $mail;

    private Project $project;

    private MonitoringMailbox $monitor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mail = new FakeMailTransport;
        $this->app->instance(MailTransport::class, $this->mail);
        $this->project = $this->project($this->org());
        $cipher = app(CredentialCipher::class);
        $this->monitor = MonitoringMailbox::create([
            'project_id' => null, 'email_address' => 'monitor@example.com',
            'smtp_hostname' => 'smtp.hostinger.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl', 'smtp_username' => 'monitor@example.com',
            'smtp_password_enc' => $cipher->encrypt('synthetic-monitor-pw', 'monitoring_mailbox.smtp'),
            'imap_hostname' => 'imap.hostinger.com', 'imap_port' => 993, 'imap_encryption' => 'ssl', 'imap_username' => 'monitor@example.com',
            'imap_password_enc' => $cipher->encrypt('synthetic-monitor-pw', 'monitoring_mailbox.imap'),
        ]);
    }

    private function worker(): Worker
    {
        // "Sleeping" moves the clock instead of waiting.
        return new Worker($this->mail, app(Credentials::class), new Diagnoser, fn (int $s) => $this->travel($s)->seconds(), pollSeconds: 20);
    }

    private function runTest(EmailAccount $account, string $type = 'full', int $budget = 60): MonitoringResult
    {
        $run = TestQueue::account($account, $type)['run'];
        $this->worker()->pass($budget);

        return MonitoringResult::where('run_id', $run->id)->firstOrFail();
    }

    public function test_healthy_account_passes_both_directions_only_after_imap_finds_the_messages(): void
    {
        $account = $this->account($this->project);
        $result = $this->runTest($account);

        $this->assertSame(['PASS', 'PASS', 'HEALTHY'], [$result->outgoing_status, $result->incoming_status, $result->overall_status]);
        $this->assertSame(2, DeliveryEvent::where('delivery_status', 'DELIVERED')->count());
        $this->assertSame(0, Diagnostic::count());

        $account->refresh();
        $this->assertSame('HEALTHY', $account->overall_status);
        $this->assertNotNull($account->last_successful_incoming_at);
        $run = MonitoringRun::firstOrFail();
        $this->assertSame(['COMPLETED', 1, 0], [$run->status, $run->passed_accounts, $run->pending_accounts]);
        $this->assertNull(MonitoringJob::firstOrFail()->active_account_id);

        // Passwords were decrypted only for the connection.
        $this->assertSame(['synthetic-pw', 'synthetic-monitor-pw'], array_column($this->mail->sent, 'password'));
    }

    public function test_employee_mailbox_is_never_changed(): void
    {
        $account = $this->account($this->project);
        $this->runTest($account);

        foreach ($this->mail->opened as $open) {
            if ($open['user'] === $account->imap_username) {
                $this->assertFalse($open['writable'], 'employee mailbox must be opened read-only');
            }
        }
        $this->assertSame(['monitor@example.com'], array_values(array_unique(array_column($this->mail->deleted, 'user'))));
        $this->assertCount(1, $this->mail->mail[$account->email_address], 'the incoming test message stays in the employee inbox');
        $this->assertSame([], array_values($this->mail->mail['monitor@example.com'] ?? []), 'our own test message was cleaned up');
    }

    public function test_test_messages_can_be_kept_in_the_monitoring_mailbox(): void
    {
        config(['ehm.engine.keep_test_messages' => true]);
        $account = $this->account($this->project);
        $this->runTest($account);

        $this->assertSame('HEALTHY', $account->refresh()->overall_status);
        $this->assertSame([], $this->mail->deleted, 'nothing is removed from any mailbox');
        $this->assertCount(1, $this->mail->mail['monitor@example.com'], 'the outgoing test message stays in the monitoring inbox');
        $this->assertCount(1, $this->mail->mail[$account->email_address], 'the incoming test message stays in the employee inbox');
    }

    public function test_sent_copy_is_saved_only_when_the_account_opts_in(): void
    {
        $account = $this->account($this->project);
        $this->runTest($account);
        $this->assertSame([], $this->mail->sentCopies, 'off by default: nothing is written to the employee mailbox');

        $account->update(['save_sent_copy' => true]);
        $this->runTest($account);
        $outgoing = DeliveryEvent::where('direction', 'outgoing')->latest('id')->firstOrFail();
        $this->assertSame([['user' => $account->imap_username, 'test_id' => $outgoing->test_id]], $this->mail->sentCopies);
    }

    public function test_failing_to_save_the_sent_copy_does_not_change_the_result(): void
    {
        $account = $this->account($this->project);
        $account->update(['save_sent_copy' => true]);
        $this->mail->sentCopyFailures[$account->imap_username] = new Failure('IMAP', 'imap_append', 'imap_no', 'TRYCREATE', null, 'NO [TRYCREATE] no such folder');
        $result = $this->runTest($account);

        $this->assertSame('HEALTHY', $result->overall_status);
        $this->assertSame([], $this->mail->sentCopies);
    }

    public function test_smtp_250_without_arrival_is_never_a_pass(): void
    {
        $account = $this->account($this->project, ['delivery_timeout_s' => 60]);
        $this->mail->drop['monitor@example.com'] = true;
        $result = $this->runTest($account, 'outgoing', budget: 600);

        $this->assertSame(['DELAYED', 'DEGRADED'], [$result->outgoing_status, $result->overall_status]);
        $event = DeliveryEvent::where('direction', 'outgoing')->firstOrFail();
        $this->assertSame(['DELAYED', '250'], [$event->delivery_status, $event->smtp_response_code]);
        $d = Diagnostic::firstOrFail();
        $this->assertSame(['DELIVERY_FAILURE', 'DELAYED'], [$d->category, $d->status]);
    }

    public function test_late_arrival_updates_only_the_delivery_event(): void
    {
        $account = $this->account($this->project, ['delivery_timeout_s' => 60]);
        $this->mail->drop['monitor@example.com'] = true;
        $result = $this->runTest($account, 'outgoing', budget: 600);

        $this->mail->deliver('monitor@example.com', $this->mail->testIds('OUT')[0]);
        $this->worker()->pass(5);
        $this->assertSame('DELAYED', DeliveryEvent::where('direction', 'outgoing')->value('delivery_status'), 'not re-checked within 15 minutes, however often cron runs');

        $this->travel(16)->minutes();
        $this->worker()->pass(5);
        $event = DeliveryEvent::where('direction', 'outgoing')->firstOrFail();
        $this->assertSame('DELIVERED', $event->delivery_status);
        $this->assertStringContainsString('late', $event->error_summary);
        $this->assertSame('DELAYED', $result->fresh()->outgoing_status, 'the recorded result does not change');
    }

    public function test_wrong_password_is_an_authentication_failure_and_not_retried(): void
    {
        $account = $this->account($this->project);
        $this->mail->sendFailures[$account->smtp_username] = new Failure('SMTP', 'auth', 'smtp_reply', '535', '5.7.8', '535 5.7.8 authentication failed');
        $result = $this->runTest($account);

        $this->assertSame(['FAILED', 'PASS', 'DEGRADED'], [$result->outgoing_status, $result->incoming_status, $result->overall_status]);
        $this->assertSame('AUTHENTICATION_FAILURE', Diagnostic::findOrFail($result->outgoing_diagnostic_id)->category);
        $job = MonitoringJob::firstOrFail();
        $this->assertSame(['DONE', 0], [$job->status, $job->attempts]);
    }

    public function test_broken_monitoring_mailbox_makes_results_inconclusive_not_failed(): void
    {
        $account = $this->account($this->project);
        $this->mail->verifyFailures['monitor@example.com'] = new Failure('IMAP', 'imap_login', 'imap_no', 'AUTHENTICATIONFAILED', response: 'NO [AUTHENTICATIONFAILED] Invalid');
        $result = $this->runTest($account);

        $this->assertSame(['INCONCLUSIVE', 'INCONCLUSIVE', 'INCONCLUSIVE'], [$result->outgoing_status, $result->incoming_status, $result->overall_status]);
        $this->assertSame([], $this->mail->sent, 'nothing is sent while the monitoring mailbox is down');
        $this->assertSame(['MONITORING_INFRASTRUCTURE_FAILURE'], Diagnostic::pluck('category')->unique()->values()->all());
        $this->monitor->refresh();
        $this->assertSame('FAILING', $this->monitor->status);
        $this->assertNotEmpty($this->monitor->last_error);
    }

    public function test_temporary_failure_is_retried_later(): void
    {
        $account = $this->account($this->project);
        $temp = new Failure('SMTP', 'connect', 'timeout', transient: true);
        $this->mail->sendFailures[$account->smtp_username] = $temp;
        $this->mail->sendFailures['monitor@example.com'] = $temp;
        TestQueue::account($account, 'full');
        $this->worker()->pass(30);

        $job = MonitoringJob::firstOrFail();
        $this->assertSame(['QUEUED', 1], [$job->status, $job->attempts]);
        $this->assertTrue($job->available_at->isFuture());
        $this->assertSame(0, MonitoringResult::count());

        // Provider is back: the retry passes.
        $this->mail->sendFailures = [];
        $this->travel(301)->seconds();
        $this->worker()->pass(60);
        $this->assertSame('HEALTHY', MonitoringResult::firstOrFail()->overall_status);
    }

    public function test_bounce_marks_incoming_as_failed(): void
    {
        $account = $this->account($this->project);
        $this->mail->bounce[$account->email_address] = "Status: 5.1.1\nDiagnostic-Code: smtp; 550 5.1.1 User unknown";
        $result = $this->runTest($account, 'incoming');

        $this->assertSame('FAILED', $result->incoming_status);
        $d = Diagnostic::findOrFail($result->incoming_diagnostic_id);
        $this->assertSame(['MAILBOX_UNAVAILABLE', '550'], [$d->category, $d->technical['smtp_response_code']]);
        $this->assertSame('BOUNCED', DeliveryEvent::firstOrFail()->delivery_status);
    }

    public function test_message_in_spam_folder_passes_with_a_note(): void
    {
        $account = $this->account($this->project);
        $this->mail->junk[$account->email_address] = true;
        $result = $this->runTest($account, 'incoming');

        $this->assertSame('PASS', $result->incoming_status);
        $this->assertStringContainsString('spam folder', DeliveryEvent::firstOrFail()->error_summary);
    }

    public function test_missing_imap_password_is_not_configured(): void
    {
        $account = $this->account($this->project, ['imap_password_enc' => null]);
        $result = $this->runTest($account);

        $this->assertSame(['PASS', 'NOT_CONFIGURED', 'DEGRADED'], [$result->outgoing_status, $result->incoming_status, $result->overall_status]);
        $this->assertCount(1, $this->mail->sent, 'no incoming test is sent when the inbox cannot be checked');
    }

    public function test_untested_direction_keeps_its_previous_status(): void
    {
        $account = $this->account($this->project, ['incoming_status' => 'FAILED']);
        $result = $this->runTest($account, 'outgoing');
        $this->assertSame(['PASS', 'FAILED', 'DEGRADED'], [$result->outgoing_status, $result->incoming_status, $result->overall_status]);
    }

    public function test_no_secrets_reach_the_database(): void
    {
        $account = $this->account($this->project);
        $this->mail->sendFailures[$account->smtp_username] = new Failure('SMTP', 'auth', 'smtp_reply', '535', '5.7.8', '535 5.7.8 failed');
        $this->runTest($account);

        $dump = json_encode([
            DB::table('delivery_events')->get(), DB::table('diagnostics')->get(), DB::table('monitoring_results')->get(),
            DB::table('monitoring_mailboxes')->select('last_error')->get(),
        ]);
        foreach (['synthetic-pw', 'synthetic-monitor-pw', base64_encode('synthetic-pw')] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
    }

    public function test_project_run_completes_with_totals(): void
    {
        $ok = $this->account($this->project);
        $bad = $this->account($this->project);
        $this->mail->sendFailures[$bad->smtp_username] = new Failure('SMTP', 'auth', 'smtp_reply', '535', '5.7.8', '535 5.7.8 failed');
        $run = TestQueue::project($this->project)['run'];
        $this->worker()->pass(60);

        $run->refresh();
        $this->assertSame(['COMPLETED', 2, 1, 1, 0], [$run->status, $run->total_accounts, $run->passed_accounts, $run->failed_accounts, $run->pending_accounts]);
        $this->assertNull($run->active_project_id);
        $this->assertNotNull($this->project->fresh()->last_run_at);
    }

    public function test_scheduler_creates_daily_runs_and_moves_the_next_run(): void
    {
        $this->account($this->project);
        $this->project->forceFill(['next_run_at' => CarbonImmutable::parse('2026-12-14 09:00', 'UTC')])->save();
        $fresh = $this->project($this->org()); // next_run_at not set yet

        $count = (new Tick($this->worker()))->scheduleDueProjects(CarbonImmutable::parse('2026-12-14 09:01', 'UTC'));

        $this->assertSame(1, $count);
        $this->assertSame('scheduled', MonitoringRun::firstOrFail()->run_type);
        $this->assertSame('2026-12-15 09:00', $this->project->fresh()->next_run_at->format('Y-m-d H:i'));
        $this->assertSame('2026-12-15 09:00', $fresh->fresh()->next_run_at->format('Y-m-d H:i'));
        $this->assertSame(0, MonitoringRun::where('project_id', $fresh->id)->count());
    }

    public function test_mailbox_connection_test_endpoint(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin)->withHeader('X-CSRF-Token', 'x')->withSession(['_token' => 'x'])
            ->postJson("/api/v1/settings/monitoring-mailboxes/{$this->monitor->id}/test")
            ->assertOk()->assertJsonPath('status', 'OK')->assertJsonPath('last_error', null);

        $this->mail->verifyFailures['monitor@example.com'] = new Failure('SMTP', 'auth', 'smtp_reply', '535', '5.7.8', '535 5.7.8 failed');
        $response = $this->actingAs($admin)->withHeader('X-CSRF-Token', 'x')->withSession(['_token' => 'x'])
            ->postJson("/api/v1/settings/monitoring-mailboxes/{$this->monitor->id}/test")
            ->assertOk()->assertJsonPath('status', 'FAILING');
        $this->assertStringContainsString('rejected', $response->json('last_error'));
        $this->assertStringNotContainsString('synthetic', $response->getContent());
    }

    public function test_one_pass_works_through_many_batches(): void
    {
        AppSetting::updateOrCreate(['key' => 'monitoring'], ['value' => ['batch_size' => 4] + SettingsController::DEFAULTS]);
        $accounts = collect(range(1, 10))->map(fn () => $this->account($this->project));
        TestQueue::project($this->project);
        $stats = $this->worker()->pass(600);

        $this->assertSame(10, $stats['claimed']);
        $this->assertSame(10, MonitoringResult::where('overall_status', 'HEALTHY')->count());
        $this->assertSame('COMPLETED', MonitoringRun::firstOrFail()->status);
        $this->assertSame(20, DeliveryEvent::count(), 'each account tested exactly once per direction');
    }

    public function test_two_claimers_never_get_the_same_job(): void
    {
        foreach (range(1, 6) as $_) {
            $this->account($this->project);
        }
        TestQueue::project($this->project);
        $claim = (new \ReflectionClass(Worker::class))->getMethod('claim');
        $a = $claim->invoke($this->worker(), 4);
        $b = $claim->invoke($this->worker(), 4);

        $this->assertCount(4, $a);
        $this->assertCount(2, $b);
        $this->assertSame([], array_intersect(array_map(fn ($j) => $j->id, $a), array_map(fn ($j) => $j->id, $b)));
        $this->assertSame(6, MonitoringJob::where('status', 'RUNNING')->count());
    }

    public function test_helper_count_follows_settings_and_queue_size(): void
    {
        foreach (range(1, 9) as $_) {
            $this->account($this->project);
        }
        TestQueue::project($this->project);
        $set = fn (int $connections, int $batch) => AppSetting::updateOrCreate(['key' => 'monitoring'],
            ['value' => ['max_concurrent_connections' => $connections, 'batch_size' => $batch] + SettingsController::DEFAULTS]);

        $set(1, 2);
        $this->assertSame(0, Helpers::wanted(), 'one connection: no helpers');
        $set(3, 2);
        $this->assertSame(2, Helpers::wanted());
        $set(3, 25);
        $this->assertSame(0, Helpers::wanted(), 'one batch of work: no helpers needed');
    }

    public function test_send_only_helper_sends_but_leaves_checking_to_the_main_pass(): void
    {
        $account = $this->account($this->project);
        TestQueue::account($account, 'full');
        $stats = $this->worker()->sendOnly(60);

        $this->assertSame(1, $stats['claimed']);
        $this->assertSame('AWAITING', MonitoringJob::firstOrFail()->status);
        $this->assertSame(2, DeliveryEvent::where('delivery_status', 'DELIVERY_PENDING')->count());

        $this->worker()->pass(60);
        $this->assertSame('HEALTHY', MonitoringResult::firstOrFail()->overall_status);
    }

    public function test_jobs_of_a_crashed_helper_are_queued_again_at_the_end_of_the_pass(): void
    {
        $account = $this->account($this->project);
        TestQueue::account($account, 'full');
        MonitoringJob::query()->update(['status' => 'RUNNING', 'locked_at' => now(), 'locked_by' => 'host:999']);

        $this->assertSame(0, $this->worker()->releaseOrphans(['host:111']), 'other owners are left alone');
        $this->assertSame(1, $this->worker()->releaseOrphans(['host:999']));
        $job = MonitoringJob::firstOrFail();
        $this->assertSame(['QUEUED', null, 1], [$job->status, $job->locked_by, $job->attempts]);
    }
}
