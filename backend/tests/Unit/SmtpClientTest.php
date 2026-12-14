<?php

namespace Tests\Unit;

use App\Monitoring\MailFailure;
use App\Monitoring\Net\Endpoint;
use App\Monitoring\Smtp\SmtpClient;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\ScriptedStream;
use Tests\Fakes\StaticConnector;

class SmtpClientTest extends TestCase
{
    private function client(array $lines, bool $tls = true): array
    {
        $stream = new ScriptedStream($lines, $tls);

        return [new SmtpClient(new StaticConnector($stream), 'monitor.example.com'), $stream];
    }

    private function endpoint(int $port = 465): Endpoint
    {
        return new Endpoint('smtp.example.com', $port, $port === 465 ? 'ssl' : 'starttls', 'user@example.com', 'synthetic-pw');
    }

    public function test_sends_with_auth_plain_and_dot_stuffing(): void
    {
        [$client, $stream] = $this->client([
            '220 smtp.example.com ESMTP',
            '250-smtp.example.com', '250-SIZE 52428800', '250-AUTH PLAIN LOGIN', '250 8BITMIME',
            '235 2.7.0 Authentication successful',
            '250 2.1.0 Ok', '250 2.1.5 Ok', '354 End data with <CR><LF>.<CR><LF>',
            '250 2.0.0 Ok: queued as ABC123',
        ]);
        $client->open($this->endpoint());
        $client->authenticate('user@example.com', 'synthetic-pw');
        $reply = $client->send('user@example.com', 'monitor@example.com', "Subject: t\n\n.hidden line\nend");

        $this->assertSame(250, $reply->code);
        $this->assertSame('2.0.0', $reply->enhanced());
        $this->assertStringContainsString('AUTH PLAIN '.base64_encode("\0user@example.com\0synthetic-pw"), $stream->written);
        $this->assertStringContainsString("\r\n..hidden line\r\nend\r\n.\r\n", $stream->written);
        $this->assertStringContainsString("RCPT TO:<monitor@example.com>\r\n", $stream->written);
    }

    public function test_port_587_without_starttls_fails_and_never_sends_the_login(): void
    {
        [$client, $stream] = $this->client(['220 hi', '250-smtp.example.com', '250 AUTH PLAIN LOGIN'], tls: false);
        try {
            $client->open($this->endpoint(587));
            $this->fail('expected failure');
        } catch (MailFailure $e) {
            $this->assertSame('starttls_unavailable', $e->failure->kind);
        }
        $this->assertStringNotContainsString('AUTH', $stream->written);
        $this->assertFalse($stream->tls);
    }

    public function test_port_587_upgrades_with_starttls_then_says_ehlo_again(): void
    {
        [$client, $stream] = $this->client([
            '220 hi', '250-smtp.example.com', '250 STARTTLS', '220 2.0.0 Ready to start TLS',
            '250-smtp.example.com', '250 AUTH LOGIN', '334 VXNlcm5hbWU6', '334 UGFzc3dvcmQ6', '235 ok',
        ], tls: false);
        $client->open($this->endpoint(587));
        $client->authenticate('user@example.com', 'synthetic-pw');
        $this->assertTrue($stream->tls);
        $this->assertSame(2, substr_count($stream->written, 'EHLO monitor.example.com'));
        $this->assertStringContainsString(base64_encode('synthetic-pw')."\r\n", $stream->written);
    }

    public function test_rejected_login_is_reported_without_the_password(): void
    {
        [$client] = $this->client(['220 hi', '250-x', '250 AUTH PLAIN', '535 5.7.8 Error: authentication failed: UGFzc3dvcmQ6']);
        $client->open($this->endpoint());
        try {
            $client->authenticate('user@example.com', 'synthetic-pw');
            $this->fail('expected failure');
        } catch (MailFailure $e) {
            $f = $e->failure;
            $this->assertSame(['auth', 'smtp_reply', '535', '5.7.8', false], [$f->stage, $f->kind, $f->code, $f->enhanced, $f->transient]);
            $this->assertStringNotContainsString('synthetic-pw', json_encode($f->toArray()));
            $this->assertStringNotContainsString(base64_encode("\0user@example.com\0synthetic-pw"), json_encode($f->toArray()));
        }
    }

    public function test_temporary_reply_is_marked_transient(): void
    {
        [$client] = $this->client(['220 hi', '250 x', '421 4.7.0 Too many connections, try again later']);
        $client->open($this->endpoint());
        try {
            $client->send('a@example.com', 'b@example.com', 'x');
            $this->fail('expected failure');
        } catch (MailFailure $e) {
            $this->assertTrue($e->failure->transient);
            $this->assertSame('mail_from', $e->failure->stage);
        }
    }

    public function test_addresses_with_line_breaks_are_refused(): void
    {
        [$client, $stream] = $this->client(['220 hi', '250 x']);
        $client->open($this->endpoint());
        $this->expectException(MailFailure::class);
        $client->send("a@example.com>\r\nRCPT TO:<evil@example.org", 'b@example.com', 'x');
    }
}
