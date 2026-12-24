<?php

namespace Tests\Unit;

use App\Monitoring\Diagnoser;
use App\Monitoring\Failure;
use App\Monitoring\Status;
use App\Monitoring\Transport\Bounce;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DiagnoserTest extends TestCase
{
    public static function cases(): array
    {
        $smtp = fn (string $stage, string $code, ?string $enh, string $text, bool $t = false) => new Failure('SMTP', $stage, 'smtp_reply', $code, $enh, "{$code} {$text}", $t);

        return [
            'auth 535' => [$smtp('auth', '535', '5.7.8', 'authentication failed'), 'AUTHENTICATION_FAILURE', 'CONFIRMED', false],
            'auth 534' => [$smtp('auth', '534', '5.7.9', 'Please log in with your web browser'), 'AUTHENTICATION_FAILURE', 'CONFIRMED', false],
            'rate limit' => [$smtp('mail_from', '451', '4.7.1', 'Rate limit exceeded', true), 'RATE_LIMITED', 'TEMPORARY', true],
            'temporary' => [$smtp('rcpt_to', '450', '4.2.0', 'try again later', true), 'TEMPORARY_PROVIDER_FAILURE', 'TEMPORARY', true],
            'mailbox full' => [$smtp('rcpt_to', '552', '5.2.2', 'Mailbox full'), 'MAILBOX_FULL', 'CONFIRMED', false],
            'quota 452' => [$smtp('rcpt_to', '452', '4.2.2', 'over quota', true), 'MAILBOX_FULL', 'CONFIRMED', false],
            'server disk full 452' => [$smtp('mail_from', '452', '4.3.1', 'Insufficient system storage', true), 'TEMPORARY_PROVIDER_FAILURE', 'TEMPORARY', true],
            'server disk full 452 without enhanced code' => [$smtp('mail_from', '452', null, 'Requested action not taken: insufficient system storage', true), 'TEMPORARY_PROVIDER_FAILURE', 'TEMPORARY', true],
            'mailbox full said only in words' => [$smtp('rcpt_to', '550', null, 'Mailbox quota exceeded'), 'MAILBOX_FULL', 'CONFIRMED', false],
            'sending quota is not a full mailbox' => [$smtp('data', '550', '5.4.5', 'Daily user sending quota exceeded'), 'SMTP_FAILURE', 'CONFIRMED', false],
            'unknown user' => [$smtp('rcpt_to', '550', '5.1.1', 'User unknown'), 'MAILBOX_UNAVAILABLE', 'CONFIRMED', false],
            'unknown user without enhanced code' => [$smtp('rcpt_to', '550', null, 'No such user here'), 'MAILBOX_UNAVAILABLE', 'CONFIRMED', false],
            'policy' => [$smtp('data', '554', '5.7.1', 'Message rejected due to DMARC policy'), 'DELIVERY_FAILURE', 'CONFIRMED', false],
            'other 5xx' => [$smtp('data', '554', null, 'Transaction failed'), 'SMTP_FAILURE', 'CONFIRMED', false],
            'nxdomain' => [new Failure('DNS', 'dns', 'dns_nxdomain'), 'DNS_FAILURE', 'CONFIRMED', false],
            'private' => [new Failure('DNS', 'dns', 'private_address'), 'CONFIGURATION_ERROR', 'CONFIRMED', false],
            'refused' => [new Failure('SMTP', 'connect', 'refused'), 'CONNECTION_FAILURE', 'SUSPECTED', true],
            'timeout' => [new Failure('SMTP', 'connect', 'timeout', transient: true), 'CONNECTION_FAILURE', 'TEMPORARY', true],
            'bad certificate' => [new Failure('TLS', 'tls', 'tls_cert'), 'TLS_FAILURE', 'CONFIRMED', false],
            'handshake' => [new Failure('TLS', 'tls', 'tls_handshake'), 'TLS_FAILURE', 'SUSPECTED', true],
            'no starttls' => [new Failure('SMTP', 'starttls', 'starttls_unavailable'), 'CONFIGURATION_ERROR', 'CONFIRMED', false],
            'imap login' => [new Failure('IMAP', 'imap_login', 'imap_no', 'AUTHENTICATIONFAILED'), 'AUTHENTICATION_FAILURE', 'CONFIRMED', false],
            'imap unavailable' => [new Failure('IMAP', 'imap_login', 'imap_no', 'UNAVAILABLE', transient: true), 'TEMPORARY_PROVIDER_FAILURE', 'TEMPORARY', true],
            'imap other' => [new Failure('IMAP', 'imap_search', 'imap_bad'), 'IMAP_FAILURE', 'SUSPECTED', true],
            'not delivered' => [new Failure('IMAP', 'delivery_wait', 'not_delivered'), 'DELIVERY_FAILURE', 'TEMPORARY', true],
            'bounce unknown user' => [new Failure('SMTP', 'bounce', 'bounced', '550', '5.1.1'), 'MAILBOX_UNAVAILABLE', 'CONFIRMED', false],
            'bounce full, cPanel wording' => [new Failure('SMTP', 'bounce', 'bounced', '550', '5.7.0', '550 Mailbox is full / Blocks limit exceeded / Inode limit exceeded'), 'MAILBOX_FULL', 'CONFIRMED', false],
            'bounce full, code only' => [new Failure('SMTP', 'bounce', 'bounced', '550', '5.2.2'), 'MAILBOX_FULL', 'CONFIRMED', false],
            'bounce policy' => [new Failure('SMTP', 'bounce', 'bounced', '550', '5.7.0', '550 5.7.0 Message rejected by policy'), 'DELIVERY_FAILURE', 'CONFIRMED', false],
            'bounce sending quota' => [new Failure('SMTP', 'bounce', 'bounced', '550', '5.4.5', '550 5.4.5 Daily user sending quota exceeded'), 'DELIVERY_FAILURE', 'CONFIRMED', false],
            'missing password' => [new Failure('IMAP', 'credentials', 'missing_password'), 'NOT_CONFIGURED', 'CONFIRMED', false],
            'decrypt failed' => [new Failure('SMTP', 'credentials', 'decrypt_failed'), 'MONITORING_INFRASTRUCTURE_FAILURE', 'CONFIRMED', false],
            'unclassified' => [new Failure('SYSTEM', 'worker', 'internal_error'), 'UNKNOWN_ERROR', 'SUSPECTED', true],
        ];
    }

    #[DataProvider('cases')]
    public function test_classifies(Failure $f, string $category, string $certainty, bool $retry): void
    {
        $d = (new Diagnoser)->diagnose($f, 'outgoing');
        $this->assertSame([$category, $certainty, $retry], [$d['category'], $d['certainty'], $d['retry_recommended']]);
        $this->assertNotEmpty($d['explanation']);
        $this->assertNotEmpty($d['recommended_action']);
        $this->assertSame($d, (new Diagnoser)->diagnose($f, 'outgoing'), 'deterministic');
    }

    public function test_delayed_delivery_has_delayed_status(): void
    {
        $this->assertSame('DELAYED', (new Diagnoser)->diagnose(new Failure('IMAP', 'delivery_wait', 'not_delivered'), 'incoming')['status']);
    }

    public function test_monitoring_side_failures_are_inconclusive_not_the_employees_fault(): void
    {
        $d = (new Diagnoser)->diagnose(new Failure('IMAP', 'imap_login', 'imap_no', 'AUTHENTICATIONFAILED'), 'outgoing', 'monitoring');
        $this->assertSame(['MONITORING_INFRASTRUCTURE_FAILURE', 'INCONCLUSIVE', 'INCONCLUSIVE'], [$d['category'], $d['status'], $d['certainty']]);
    }

    public function test_wording_follows_the_failing_server_not_the_test_direction(): void
    {
        $smtpAuth = new Failure('SMTP', 'auth', 'smtp_reply', '535', '5.7.8', '535 authentication failed');
        $imapAuth = new Failure('IMAP', 'imap_login', 'imap_no', 'AUTHENTICATIONFAILED', null, 'NO [AUTHENTICATIONFAILED] Invalid credentials');
        $d = new Diagnoser;

        // The incoming test sends from the monitoring mailbox: an SMTP failure there is a sending problem.
        $this->assertStringContainsString('cannot send email', $d->diagnose($smtpAuth, 'incoming', 'monitoring')['explanation']);
        $imap = $d->diagnose($imapAuth, 'outgoing', 'monitoring')['explanation'];
        $this->assertStringContainsString('incoming mail server (IMAP) rejected', $imap);
        $this->assertStringNotContainsString('cannot send', $imap);
    }

    public function test_bounce_report_parsing(): void
    {
        $b = Bounce::parse("Reporting-MTA: dns; mx.example.com\nStatus: 5.1.1\nDiagnostic-Code: smtp; 550 5.1.1 <x@example.com>: Recipient address rejected: User unknown\n");
        $this->assertSame(['550', '5.1.1'], [$b->code, $b->enhanced]);
        $this->assertStringContainsString('User unknown', $b->text);
    }

    public function test_sanitize_strips_control_characters_and_truncates(): void
    {
        $this->assertSame('a b', Failure::sanitize("a\r\n\x07b"));
        $this->assertSame(300, strlen(Failure::sanitize(str_repeat('x', 900))));
    }

    public static function overall(): array
    {
        return [
            ['PASS', 'PASS', 'HEALTHY'], ['FAILED', 'FAILED', 'FAILED'], ['PASS', 'FAILED', 'DEGRADED'],
            ['DELAYED', 'PASS', 'DEGRADED'], ['INCONCLUSIVE', 'PASS', 'INCONCLUSIVE'], ['INCONCLUSIVE', 'FAILED', 'DEGRADED'],
            ['PENDING', 'PENDING', 'UNKNOWN'], ['NOT_CONFIGURED', 'PASS', 'DEGRADED'],
        ];
    }

    #[DataProvider('overall')]
    public function test_overall_status(string $in, string $out, string $expected): void
    {
        $this->assertSame($expected, Status::overall($in, $out));
    }
}
