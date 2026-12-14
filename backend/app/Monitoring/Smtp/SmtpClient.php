<?php

namespace App\Monitoring\Smtp;

use App\Monitoring\Failure;
use App\Monitoring\MailFailure;
use App\Monitoring\Net\Connector;
use App\Monitoring\Net\Endpoint;
use App\Monitoring\Net\LineStream;
use App\Monitoring\Net\StreamException;
use SensitiveParameter;

/**
 * Minimal SMTP client (RFC 5321) for one test message. Port 465 is implicit TLS; port 587
 * requires STARTTLS. If the server does not offer it, the test fails: there is no plaintext
 * fallback. Only server replies are kept for diagnostics, never what we send (AUTH lines).
 */
final class SmtpClient
{
    private ?LineStream $stream = null;

    /** @var array<string, string> EHLO keywords => parameters */
    private array $extensions = [];

    private int $started = 0;

    private ?string $host = null;

    public function __construct(private readonly Connector $connector, private readonly string $heloName) {}

    public function open(Endpoint $e): void
    {
        $this->started = hrtime(true);
        $this->host = $e->host;
        $this->stream = $this->connector->connect($e, 'SMTP');
        $this->expect($this->read('greeting'), [220], 'greeting');
        $this->ehlo();
        if ($e->encryption === 'starttls') {
            if (! isset($this->extensions['STARTTLS'])) {
                $this->fail('starttls', 'starttls_unavailable', 'Server did not offer STARTTLS on port '.$e->port);
            }
            $this->command('STARTTLS', 'starttls', [220]);
            try {
                $this->stream->startTls();
            } catch (StreamException $x) {
                throw new MailFailure(new Failure('TLS', 'tls', $x->kind, response: Failure::sanitize($x->getMessage()), durationMs: $this->ms(), host: $this->host));
            }
            $this->ehlo();
        }
    }

    public function tlsInfo(): ?string
    {
        return $this->stream?->tlsInfo();
    }

    public function authenticate(string $username, #[SensitiveParameter] string $password): void
    {
        $mechanisms = preg_split('/\s+/', strtoupper($this->extensions['AUTH'] ?? '')) ?: [];
        if (in_array('PLAIN', $mechanisms, true)) {
            $this->command('AUTH PLAIN '.base64_encode("\0{$username}\0{$password}"), 'auth', [235]);
        } elseif (in_array('LOGIN', $mechanisms, true)) {
            $this->command('AUTH LOGIN', 'auth', [334]);
            $this->command(base64_encode($username), 'auth', [334]);
            $this->command(base64_encode($password), 'auth', [235]);
        } else {
            $this->fail('auth', 'auth_mechanism', 'Server offers no PLAIN or LOGIN authentication: '.($this->extensions['AUTH'] ?? 'none'));
        }
    }

    /** Sends one message. Returns the final 250 reply (the server accepted it, nothing more). */
    public function send(string $from, string $to, string $message): Reply
    {
        foreach ([$from, $to] as $address) {
            if (preg_match('/[\r\n<>\s]/', $address)) {
                $this->fail('mail_from', 'protocol_error', 'Invalid address');
            }
        }
        $this->command("MAIL FROM:<{$from}>", 'mail_from', [250]);
        $this->command("RCPT TO:<{$to}>", 'rcpt_to', [250, 251]);
        $this->command('DATA', 'data', [354]);
        // Normalize line endings and dot-stuff (RFC 5321 4.5.2).
        $body = preg_replace("/\r?\n/", "\r\n", rtrim($message, "\r\n"));
        $body = preg_replace('/^\./m', '..', $body);
        $this->write($body."\r\n.\r\n", 'data');

        return $this->expect($this->read('data'), [250], 'data');
    }

    public function quit(): void
    {
        if ($this->stream) {
            try {
                $this->stream->write("QUIT\r\n");
                $this->stream->readLine();
            } catch (\Throwable) {
                // best effort
            }
            $this->stream->close();
            $this->stream = null;
        }
    }

    private function ehlo(): void
    {
        $reply = $this->command('EHLO '.$this->heloName, 'ehlo', [250]);
        $this->extensions = [];
        foreach (array_slice($reply->lines, 1) as $line) {
            $parts = preg_split('/[\s=]+/', trim($line), 2);
            $this->extensions[strtoupper($parts[0])] = $parts[1] ?? '';
        }
    }

    /** @param int[] $ok */
    private function command(string $line, string $stage, array $ok): Reply
    {
        $this->write($line."\r\n", $stage);

        return $this->expect($this->read($stage), $ok, $stage);
    }

    /** @param int[] $ok */
    private function expect(Reply $reply, array $ok, string $stage): Reply
    {
        if (! in_array($reply->code, $ok, true)) {
            throw new MailFailure(new Failure(
                'SMTP', $stage, 'smtp_reply', (string) $reply->code, $reply->enhanced(),
                Failure::sanitize($reply->code.' '.$reply->text()),
                transient: $reply->code >= 400 && $reply->code < 500,
                tls: $this->stream?->tlsInfo(), durationMs: $this->ms(), host: $this->host,
            ));
        }

        return $reply;
    }

    private function read(string $stage): Reply
    {
        $lines = [];
        for ($i = 0; $i < 100; $i++) {
            try {
                $line = $this->stream->readLine();
            } catch (StreamException $x) {
                $this->fail($stage, $x->kind, null, transient: true);
            }
            if (! preg_match('/^(\d{3})([ -])(.*)$/', $line, $m)) {
                $this->fail($stage, 'protocol_error', 'Unexpected reply: '.$line);
            }
            $lines[] = $m[3];
            if ($m[2] === ' ') {
                return new Reply((int) $m[1], $lines);
            }
        }
        $this->fail($stage, 'protocol_error', 'Reply too long');
    }

    private function write(string $data, string $stage): void
    {
        try {
            $this->stream->write($data);
        } catch (StreamException $x) {
            $this->fail($stage, $x->kind, null, transient: true);
        }
    }

    private function fail(string $stage, string $kind, ?string $detail, bool $transient = false): never
    {
        throw new MailFailure(new Failure('SMTP', $stage, $kind, response: Failure::sanitize($detail), transient: $transient,
            tls: $this->stream?->tlsInfo(), durationMs: $this->ms(), host: $this->host));
    }

    private function ms(): int
    {
        return $this->started ? (int) ((hrtime(true) - $this->started) / 1_000_000) : 0;
    }
}
