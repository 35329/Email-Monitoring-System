<?php

namespace Tests\Feature;

use App\Alerts\AlertMailer;
use App\Alerts\Alerts;
use App\Models\Diagnostic;
use App\Models\Employee;
use App\Models\Incident;
use App\Models\MonitoringMailbox;
use App\Models\MonitoringResult;
use App\Models\MonitoringRun;
use App\Models\NotificationLog;
use App\Models\Project;
use App\Models\ProjectNotificationSetting;
use App\Monitoring\Credentials;
use App\Monitoring\Diagnoser;
use App\Monitoring\Failure;
use App\Monitoring\TestQueue;
use App\Monitoring\Transport\MailTransport;
use App\Monitoring\Worker;
use App\Support\CredentialCipher;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;
use Tests\Fakes\FakeMailTransport;
use Tests\TestCase;

/** Alert emails go to Laravel's in-memory "array" mailer: nothing leaves the machine. */
class AlertsTest extends TestCase
{
    private FakeMailTransport $mail;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mail = new FakeMailTransport;
        $this->app->instance(MailTransport::class, $this->mail);
        $this->project = $this->project($this->org());
        $cipher = app(CredentialCipher::class);
        MonitoringMailbox::create([
            'project_id' => null, 'email_address' => 'monitor@example.com',
            'smtp_hostname' => 'smtp.hostinger.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl', 'smtp_username' => 'monitor@example.com',
            'smtp_password_enc' => $cipher->encrypt('synthetic-monitor-pw', 'monitoring_mailbox.smtp'),
            'imap_hostname' => 'imap.hostinger.com', 'imap_port' => 993, 'imap_encryption' => 'ssl', 'imap_username' => 'monitor@example.com',
            'imap_password_enc' => $cipher->encrypt('synthetic-monitor-pw', 'monitoring_mailbox.imap'),
        ]);
        $this->settings(['recipients' => ['ops@example.com']]);
        $this->alerts(); // first pass sets the starting point; history before it never alerts
    }

    private function settings(array $s, ?Project $project = null): void
    {
        ProjectNotificationSetting::updateOrCreate(['project_id' => ($project ?? $this->project)->id], $s + [
            'enabled' => true, 'recipients' => [], 'types' => ['ACCOUNT_FAILED', 'CREDENTIALS_REJECTED', 'MONITORING_INFRASTRUCTURE', 'RECOVERED', 'DAILY_REPORT', 'PROVIDER_FAILURES'],
            'min_severity' => 'MEDIUM', 'daily_report' => true,
        ]);
    }

    private function alerts(int $cap = 100): array
    {
        return (new Alerts(new AlertMailer($cap)))->afterPass();
    }

    private function test(array $accounts, string $type = 'full'): void
    {
        foreach ($accounts as $a) {
            TestQueue::account($a, $type);
        }
        (new Worker($this->mail, app(Credentials::class), new Diagnoser, fn (int $s) => $this->travel($s)->seconds()))->pass(600);
    }

    /** @return Email[] */
    private function sent(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())->values()->all();
    }

    private function subjects(): array
    {
        return array_map(fn (Email $e) => $e->getSubject(), $this->sent());
    }

    private function authFailure(): Failure
    {
        return new Failure('SMTP', 'auth', 'smtp_reply', '535', '5.7.8', '535 5.7.8 authentication failed');
    }

    public function test_one_alert_per_incident_and_one_recovery_email(): void
    {
        $account = $this->account($this->project);
        $this->mail->sendFailures[$account->smtp_username] = $this->authFailure();

        $this->test([$account]);
        $this->alerts();
        $this->test([$account]);
        $this->alerts();
        $this->test([$account]);
        $this->alerts();

        $this->assertSame(["[Email Health] {$account->email_address} cannot send email"], $this->subjects(), 'three failing runs, one email');
        $this->assertSame('ops@example.com', $this->sent()[0]->getTo()[0]->getAddress());
        $incident = Incident::sole();
        $this->assertSame(['CREDENTIALS_REJECTED', 'HIGH', true], [$incident->type, $incident->severity, $incident->notified]);
        $body = $this->sent()[0]->getTextBody();
        $this->assertStringContainsString('rejected the saved username or password', $body);
        $this->assertStringContainsString('535 5.7.8', $body);
        $this->assertStringNotContainsString('synthetic', $body);

        $this->mail->sendFailures = [];
        $this->test([$account]);
        $this->alerts();
        $this->assertCount(2, $this->sent());
        $this->assertStringStartsWith('[Email Health] Recovered:', $this->subjects()[1]);
        $this->assertNull($incident->fresh()->open_key);

        // It breaks again later: a new incident, a new alert.
        $this->mail->sendFailures[$account->smtp_username] = $this->authFailure();
        $this->test([$account]);
        $this->alerts();
        $this->assertCount(3, $this->sent());
        $this->assertSame(2, Incident::count());
    }

    public function test_history_before_alerts_started_is_not_alerted(): void
    {
        $this->assertSame([], $this->sent());
        $this->assertSame(0, Incident::count());
    }

    public function test_a_single_delay_is_not_an_outage_but_two_in_a_row_are(): void
    {
        $account = $this->account($this->project, ['delivery_timeout_s' => 60]);
        $this->mail->drop['monitor@example.com'] = true;

        $this->test([$account], 'outgoing');
        $this->alerts();
        $this->assertSame([], $this->sent());

        $this->test([$account], 'outgoing');
        $this->alerts();
        $this->assertCount(1, $this->sent());
        $this->assertSame('OUTGOING_FAILED', Incident::sole()->type);
    }

    public function test_inconclusive_results_neither_alert_nor_resolve(): void
    {
        $account = $this->account($this->project);
        $this->mail->sendFailures[$account->smtp_username] = $this->authFailure();
        $this->test([$account]);
        $this->alerts();

        // The monitoring mailbox breaks: results are INCONCLUSIVE.
        $this->mail->sendFailures = [];
        $this->mail->verifyFailures['monitor@example.com'] = new Failure('IMAP', 'imap_login', 'imap_no', 'AUTHENTICATIONFAILED');
        $this->test([$account]);
        $this->alerts();

        $this->assertNotNull(Incident::where('type', 'CREDENTIALS_REJECTED')->sole()->open_key, 'the account incident stays open');
        $this->assertSame(0, NotificationLog::where('notification_type', 'RECOVERED')->count());
        $this->assertSame(1, NotificationLog::where('notification_type', 'MONITORING_INFRASTRUCTURE')->where('status', 'SUPPRESSED')->count(),
            'no super admin exists in this test, so the platform alert is recorded as suppressed');
    }

    public function test_monitoring_mailbox_alert_goes_to_super_admins_once(): void
    {
        $admin = $this->superAdmin();
        $account = $this->account($this->project);
        $this->mail->verifyFailures['monitor@example.com'] = new Failure('IMAP', 'imap_login', 'imap_no', 'AUTHENTICATIONFAILED');
        $this->test([$account]);
        $this->alerts();
        $this->test([$account]);
        $this->alerts();

        $this->assertSame(['[Email Health] Monitoring mailbox monitor@example.com is not working'], $this->subjects());
        $this->assertSame($admin->email, $this->sent()[0]->getTo()[0]->getAddress());
        $this->assertSame(0, Incident::where('type', '!=', 'MONITORING_INFRASTRUCTURE')->count(), 'employees are not blamed');
    }

    public function test_type_and_severity_filters_suppress_with_a_reason(): void
    {
        $this->settings(['recipients' => ['ops@example.com'], 'types' => ['INCOMING_FAILED']]);
        $account = $this->account($this->project);
        $this->mail->sendFailures[$account->smtp_username] = $this->authFailure();
        $this->test([$account]);
        $this->alerts();

        $this->assertSame([], $this->sent());
        $log = NotificationLog::sole();
        $this->assertSame(['SUPPRESSED', 'This notification type is turned off for this project.'], [$log->status, $log->error]);

        $other = $this->project($this->org());
        $this->settings(['recipients' => ['ops@example.com'], 'min_severity' => 'CRITICAL'], $other);
        $acct = $this->account($other);
        $this->mail->sendFailures[$acct->smtp_username] = $this->authFailure();
        $this->test([$acct]);
        $this->alerts();
        $this->assertSame([], $this->sent());
        $this->assertStringContainsString('below the project\'s minimum', NotificationLog::latest('id')->first()->error);
    }

    public function test_many_failures_on_one_provider_raise_a_provider_alert(): void
    {
        $accounts = [$this->account($this->project), $this->account($this->project), $this->account($this->project), $this->account($this->project)];
        foreach (array_slice($accounts, 0, 3) as $a) {
            $this->mail->sendFailures[$a->smtp_username] = new Failure('SMTP', 'connect', 'refused');
        }
        $this->test($accounts);
        $this->alerts();

        $provider = Incident::where('type', 'PROVIDER_FAILURES')->sole();
        $this->assertStringContainsString('3 of 4 Hostinger Email accounts', $provider->summary);
        $this->assertCount(4, $this->sent(), 'three account alerts and one provider alert');
    }

    public function test_daily_report_is_sent_once_with_a_csv(): void
    {
        $ok = $this->account($this->project);
        $bad = $this->account($this->project, [
            'employee_id' => Employee::create(['project_id' => $this->project->id, 'full_name' => '=HYPERLINK("http://evil.example")', 'status' => 'active'])->id,
        ]);
        $this->mail->sendFailures[$bad->smtp_username] = $this->authFailure();
        TestQueue::project($this->project, 'scheduled');
        (new Worker($this->mail, app(Credentials::class), new Diagnoser, fn (int $s) => $this->travel($s)->seconds()))->pass(600);
        $this->alerts();
        $this->alerts();

        $reports = array_values(array_filter($this->sent(), fn (Email $e) => str_contains($e->getSubject(), 'Daily report')));
        $this->assertCount(1, $reports);
        $body = $reports[0]->getTextBody();
        $this->assertStringContainsString('Healthy:      1', $body);
        $this->assertStringContainsString("{$bad->email_address}: DEGRADED", $body);
        $attachment = $reports[0]->getAttachments()[0];
        $this->assertStringEndsWith('.csv', $attachment->getFilename());
        $csv = $attachment->getBody();
        $this->assertStringContainsString($ok->email_address, $csv);
        $this->assertStringContainsString('AUTHENTICATION_FAILURE', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv, 'spreadsheet formulas are neutralized');
    }

    public function test_manual_runs_send_no_daily_report(): void
    {
        $this->test([$this->account($this->project)]);
        $this->alerts();
        $this->assertSame(0, NotificationLog::where('notification_type', 'DAILY_REPORT')->count());
        $this->assertSame(1, MonitoringRun::count());
    }

    public function test_mail_server_problems_are_logged_without_secrets_and_do_not_stop_alerts(): void
    {
        Mail::shouldReceive('raw')->andThrow(new \RuntimeException('Failed to authenticate on SMTP server with username "alerts@example.com" using 2 possible authenticators.'));
        $account = $this->account($this->project);
        $this->mail->sendFailures[$account->smtp_username] = $this->authFailure();
        $this->test([$account]);
        $this->alerts();

        $log = NotificationLog::where('status', 'FAILED')->sole();
        $this->assertStringContainsString('username "***"', $log->error);
        $this->assertStringNotContainsString('alerts@example.com', $log->error);
    }

    public function test_emails_over_the_per_pass_limit_wait_for_the_next_pass(): void
    {
        $accounts = [$this->account($this->project), $this->account($this->project)];
        foreach ($accounts as $a) {
            $this->mail->sendFailures[$a->smtp_username] = $this->authFailure();
        }
        $this->test($accounts);
        $this->alerts(cap: 1);
        $this->assertCount(1, $this->sent());
        $this->assertSame(1, NotificationLog::where('status', 'PENDING')->count());

        $this->alerts(cap: 10);
        $this->assertCount(2, $this->sent());
        $this->assertSame(0, NotificationLog::where('status', 'PENDING')->count());
    }

    public function test_notifications_api_shows_platform_alerts_only_to_super_admins(): void
    {
        $this->superAdmin();
        $this->mail->verifyFailures['monitor@example.com'] = new Failure('IMAP', 'imap_login', 'imap_no', 'AUTHENTICATIONFAILED');
        $this->test([$this->account($this->project)]);
        $this->alerts();

        $viewer = $this->member('viewer', null, $this->project);
        $this->actingAs($viewer)->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($this->superAdmin())->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('meta.total', 1);
    }

    /** 452 is also how a server says that its own disk is full: not the employee's mailbox. */
    public function test_sending_server_out_of_space_is_not_blamed_on_the_employee(): void
    {
        $account = $this->account($this->project);
        $this->mail->sendFailures['monitor@example.com'] = new Failure('SMTP', 'rcpt_to', 'smtp_reply', '452', '4.3.1', '452 4.3.1 Insufficient system storage', transient: true);
        $this->test([$account], 'full');

        $result = MonitoringResult::where('email_account_id', $account->id)->latest('id')->firstOrFail();
        $this->assertSame('INCONCLUSIVE', $result->incoming_status);
        $this->assertSame('MONITORING_INFRASTRUCTURE_FAILURE', Diagnostic::findOrFail($result->incoming_diagnostic_id)->category);
    }

    /** The ways a mail server says "this mailbox is full". Dummy accounts, fake server replies. */
    #[DataProvider('fullMailboxReplies')]
    public function test_full_inbox_is_reported_and_alerted_as_mailbox_full(string $how, string $code, string $enhanced, string $text): void
    {
        $account = $this->account($this->project, ['email_address' => 'full.inbox@example.com']);
        if ($how === 'refused') {
            $this->mail->sendFailures['monitor@example.com'] = new Failure('SMTP', 'rcpt_to', 'smtp_reply', $code, $enhanced, "{$code} {$enhanced} {$text}", transient: $code < '500');
        } else {
            $this->mail->bounce[$account->email_address] = "Status: {$enhanced}\nDiagnostic-Code: smtp; {$code} {$text}";
        }
        $this->test([$account], 'incoming');

        $result = MonitoringResult::where('email_account_id', $account->id)->latest('id')->firstOrFail();
        $d = Diagnostic::findOrFail($result->incoming_diagnostic_id);
        $this->assertSame(['FAILED', 'MAILBOX_FULL', 'HIGH', $code], [$result->incoming_status, $d->category, $d->severity, (string) $d->technical['smtp_response_code']]);

        $this->alerts();
        $this->assertSame('INCOMING_FAILED', Incident::firstOrFail()->type);
        $this->assertCount(1, $this->sent());
        $this->assertStringContainsString('cannot receive email', $this->sent()[0]->getSubject());
    }

    public static function fullMailboxReplies(): array
    {
        return [
            'refused at once (552)' => ['refused', '552', '5.2.2', 'Mailbox full'],
            'refused for now (452)' => ['refused', '452', '4.2.2', 'The recipient inbox is out of storage space'],
            'accepted, then bounced (552)' => ['bounced', '552', '5.2.2', 'Mailbox quota exceeded'],
            'accepted, then bounced (550 5.2.2)' => ['bounced', '550', '5.2.2', 'mailbox is full'],
            'accepted, then bounced (cPanel: 550 with a policy code)' => ['bounced', '550', '5.7.0', 'Mailbox is full / Blocks limit exceeded / Inode limit exceeded'],
        ];
    }
}
