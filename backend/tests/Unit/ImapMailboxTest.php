<?php

namespace Tests\Unit;

use App\Monitoring\Diagnoser;
use App\Monitoring\Failure;
use App\Monitoring\Imap\ImapClient;
use App\Monitoring\Net\Endpoint;
use App\Monitoring\Transport\ImapMailbox;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\ScriptedStream;
use Tests\Fakes\StaticConnector;

class ImapMailboxTest extends TestCase
{
    private const ID = 'IN-2-20261224-abcdef0123';

    /** @return array{ImapMailbox, ScriptedStream} */
    private function mailbox(array $script): array
    {
        $stream = new ScriptedStream(array_merge(['* OK ready', '* CAPABILITY IMAP4rev1', 'E001 OK'], $script));
        $client = new ImapClient(new StaticConnector($stream));
        $client->open(new Endpoint('imap.example.com', 993, 'ssl', 'user@example.com', 'synthetic-pw'));

        return [new ImapMailbox($client, writable: true), $stream];
    }

    /** Laid out like Gmail's: the machine-readable part comes after a long HTML part. */
    private static function gmailBounce(string $status = '5.1.1', string $action = 'failed', string $code = '550-5.1.1'): string
    {
        return "--a\r\nContent-Type: text/plain\r\n\r\n** Address not found **\r\n\r\n--a\r\nContent-Type: text/html\r\n\r\n"
            .str_repeat("<td>filler</td>\r\n", 600)
            ."--a\r\nContent-Type: message/delivery-status\r\n\r\nReporting-MTA: dns; googlemail.com\r\n\r\n"
            ."Final-Recipient: rfc822; nobody@example.com\r\nAction: {$action}\r\nStatus: {$status}\r\n"
            ."Diagnostic-Code: smtp; {$code} The email account that you tried to reach does not exist.\r\n";
    }

    private static function replyTo(string $id): string
    {
        return "In-Reply-To: <{$id}@gmail.com>\r\nReferences: <{$id}@gmail.com>\r\n\r\n";
    }

    public function test_gmail_bounce_is_found_by_the_message_it_answers(): void
    {
        [$box, $stream] = $this->mailbox([
            'E002 OK [READ-WRITE]',
            '* SEARCH 70 71', 'E003 OK',
            '* 1 FETCH (UID 70 BODY[HEADER.FIELDS (IN-REPLY-TO REFERENCES)] {90}', self::replyTo('someone-elses-message'), ')',
            '* 2 FETCH (UID 71 BODY[HEADER.FIELDS (IN-REPLY-TO REFERENCES)] {90}', self::replyTo(strtolower(self::ID)), ')', 'E004 OK',
            '* 2 FETCH (UID 71 BODY[TEXT]<0> {9000}', self::gmailBounce(), ')', 'E005 OK',
        ]);
        $bounce = $box->findBounce(self::ID);

        $this->assertNotNull($bounce);
        $this->assertSame(['550', '5.1.1'], [$bounce->code, $bounce->enhanced]);
        $d = (new Diagnoser)->diagnose(new Failure('SMTP', 'bounce', 'bounced', $bounce->code, $bounce->enhanced, $bounce->text), 'incoming');
        $this->assertSame('MAILBOX_UNAVAILABLE', $d['category']);

        // The body of an unrelated bounce is never read, and the peek reaches past the HTML part.
        $this->assertStringNotContainsString('UID FETCH 70 (BODY.PEEK[TEXT]', $stream->written);
        $this->assertSame(1, preg_match('/UID FETCH 71 \(BODY\.PEEK\[TEXT\]<0\.(\d+)>\)/', $stream->written, $m));
        $this->assertGreaterThan(strlen(self::gmailBounce()), (int) $m[1]);
    }

    public function test_a_still_trying_notice_is_not_a_bounce(): void
    {
        [$box] = $this->mailbox([
            'E002 OK [READ-WRITE]',
            '* SEARCH 71', 'E003 OK',
            '* 2 FETCH (UID 71 BODY[HEADER.FIELDS (IN-REPLY-TO REFERENCES)] {90}', self::replyTo(strtolower(self::ID)), ')', 'E004 OK',
            '* 2 FETCH (UID 71 BODY[TEXT]<0> {9000}', self::gmailBounce('4.2.2', 'delayed', '452-4.2.2'), ')', 'E005 OK',
        ]);
        $this->assertNull($box->findBounce(self::ID));
    }

    public function test_bounce_without_reply_headers_is_found_by_its_text(): void
    {
        [$box] = $this->mailbox([
            'E002 OK [READ-WRITE]',
            '* SEARCH', 'E003 OK',
            '* SEARCH 80', 'E004 OK',
            '* 3 FETCH (UID 80 BODY[TEXT]<0> {200}', "Status: 5.1.1\r\nDiagnostic-Code: smtp; 550 5.1.1 User unknown\r\n", ')', 'E005 OK',
        ]);
        $this->assertSame('5.1.1', $box->findBounce(self::ID)?->enhanced);
    }
}
