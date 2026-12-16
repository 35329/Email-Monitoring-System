<?php

namespace Tests\Fakes;

use App\Monitoring\Failure;
use App\Monitoring\MailFailure;
use App\Monitoring\Net\Endpoint;
use App\Monitoring\Transport\Mailbox;
use App\Monitoring\Transport\MailTransport;
use App\Monitoring\Transport\SendResult;
use Carbon\CarbonImmutable;

/**
 * An in-memory mail world for tests: no network, no real email. Mailboxes are keyed by
 * address (tests use the address as login name). Rules decide what happens to each message.
 */
final class FakeMailTransport implements MailTransport
{
    /** @var array<string, list<array{test_id: string, folder: string, received_at: CarbonImmutable, bounce: ?string}>> */
    public array $mail = [];

    /** @var array<string, Failure> SMTP login name => failure on send */
    public array $sendFailures = [];

    /** @var array<string, Failure> login name => failure on verify (SMTP+IMAP login check) */
    public array $verifyFailures = [];

    /** @var array<string, Failure> IMAP login name => failure on open */
    public array $openFailures = [];

    /** @var array<string, true> recipient => accepted but never arrives */
    public array $drop = [];

    /** @var array<string, true> recipient => arrives in the spam folder */
    public array $junk = [];

    /** @var array<string, string> recipient => bounce report text sent back to the sender */
    public array $bounce = [];

    /** @var list<array{from: string, to: string, test_id: string, password: ?string}> */
    public array $sent = [];

    /** @var list<array{user: string, writable: bool}> */
    public array $opened = [];

    /** @var list<array{user: string, test_id: string}> */
    public array $deleted = [];

    public function send(Endpoint $smtp, string $from, string $to, string $message): SendResult
    {
        if (isset($this->sendFailures[$smtp->username])) {
            throw new MailFailure($this->sendFailures[$smtp->username]);
        }
        preg_match('/^X-EHM-Test-Id: (\S+)/m', $message, $m);
        $testId = $m[1];
        $this->sent[] = ['from' => $from, 'to' => $to, 'test_id' => $testId, 'password' => $smtp->password];
        $now = CarbonImmutable::now('UTC');
        if (isset($this->bounce[$to])) {
            $this->mail[$from][] = ['test_id' => $testId, 'folder' => 'INBOX', 'received_at' => $now,
                'bounce' => $this->bounce[$to]."\nOriginal message: X-EHM-Test-Id: {$testId}"];
        } elseif (! isset($this->drop[$to])) {
            $this->deliver($to, $testId, isset($this->junk[$to]) ? 'INBOX.Junk' : 'INBOX');
        }

        return new SendResult('250', '2.0.0', '250 2.0.0 Ok: queued', 'TLSv1.3 TLS_AES_256_GCM_SHA384', $now, 120);
    }

    public function deliver(string $to, string $testId, string $folder = 'INBOX'): void
    {
        $this->mail[$to][] = ['test_id' => $testId, 'folder' => $folder, 'received_at' => CarbonImmutable::now('UTC'), 'bounce' => null];
    }

    /** @var list<array{user: string, test_id: string}> copies saved in a Sent folder */
    public array $sentCopies = [];

    /** @var array<string, Failure> IMAP login name => failure on saveSentCopy */
    public array $sentCopyFailures = [];

    public function saveSentCopy(Endpoint $imap, string $message): void
    {
        if (isset($this->sentCopyFailures[$imap->username])) {
            throw new MailFailure($this->sentCopyFailures[$imap->username]);
        }
        preg_match('/^X-EHM-Test-Id: (\S+)/m', $message, $m);
        $this->sentCopies[] = ['user' => $imap->username, 'test_id' => $m[1]];
    }

    public function verify(Endpoint $smtp, Endpoint $imap): void
    {
        if (isset($this->verifyFailures[$smtp->username])) {
            throw new MailFailure($this->verifyFailures[$smtp->username]);
        }
    }

    public function openMailbox(Endpoint $imap, bool $writable): Mailbox
    {
        if (isset($this->openFailures[$imap->username])) {
            throw new MailFailure($this->openFailures[$imap->username]);
        }
        $this->opened[] = ['user' => $imap->username, 'writable' => $writable];

        return new FakeMailbox($this, $imap->username, $writable);
    }

    /** Test IDs of every message sent so far, by direction prefix (OUT / IN). */
    public function testIds(string $prefix): array
    {
        return array_values(array_filter(array_column($this->sent, 'test_id'), fn ($id) => str_starts_with($id, $prefix.'-')));
    }
}
