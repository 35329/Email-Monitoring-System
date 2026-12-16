<?php

namespace Tests\Unit;

use App\Monitoring\Imap\ImapClient;
use App\Monitoring\MailFailure;
use App\Monitoring\Net\Endpoint;
use LogicException;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\ScriptedStream;
use Tests\Fakes\StaticConnector;

class ImapClientTest extends TestCase
{
    private function open(array $after): array
    {
        $stream = new ScriptedStream(array_merge([
            '* OK IMAP ready',
            '* CAPABILITY IMAP4rev1 UIDPLUS SPECIAL-USE', 'E001 OK done',
        ], $after));
        $client = new ImapClient(new StaticConnector($stream));
        $client->open(new Endpoint('imap.example.com', 993, 'ssl', 'user@example.com', 'synthetic-pw'));

        return [$client, $stream];
    }

    public function test_sent_copy_is_appended_as_read_to_the_special_use_sent_folder(): void
    {
        [$client, $stream] = $this->open([
            '* LIST (\\HasNoChildren) "." "INBOX.Drafts"', '* LIST (\\HasNoChildren \\Sent) "." "INBOX.Sent"', 'E002 OK',
            '+ go ahead', 'E003 OK [APPENDUID 1 9] done',
        ]);
        $message = "Subject: test\r\n\r\nbody\r\n";
        $this->assertSame('INBOX.Sent', $client->sentFolder());
        $client->append('INBOX.Sent', $message);

        $this->assertStringContainsString('E003 APPEND "INBOX.Sent" (\\Seen) {'.strlen($message)."}\r\n".$message."\r\n", $stream->written);
        $this->assertStringNotContainsString('STORE', $stream->written);
        $this->assertStringNotContainsString('SELECT', $stream->written);
    }

    public function test_employee_mailbox_is_examined_read_only_and_only_dates_are_fetched(): void
    {
        [$client, $stream] = $this->open([
            'E002 OK logged in', '* CAPABILITY IMAP4rev1 UIDPLUS', 'E003 OK',
            '* 12 EXISTS', 'E004 OK [READ-ONLY] EXAMINE completed',
            '* SEARCH 42', 'E005 OK',
            '* 7 FETCH (UID 42 INTERNALDATE "14-Dec-2026 09:01:02 +0400")', 'E006 OK',
        ]);
        $client->login('user@example.com', 'synthetic-pw');
        $client->examine();
        $this->assertSame([42], $client->searchTestId('IN-1-20261214-abc'));
        $this->assertSame('2026-12-14 05:01:02', $client->internalDate(42)->format('Y-m-d H:i:s'));

        $this->assertStringContainsString('EXAMINE "INBOX"', $stream->written);
        $this->assertStringNotContainsString('SELECT', $stream->written);
        $this->assertStringNotContainsString('BODY', $stream->written);
        $this->assertMatchesRegularExpression('/UID SEARCH SINCE \\d{1,2}-[A-Z][a-z]{2}-\\d{4} HEADER X-EHM-Test-Id "IN-1-20261214-abc"/', $stream->written);

        // Nothing can be changed or read in a read-only mailbox, even by mistake.
        $this->expectException(LogicException::class);
        $client->delete([42]);
    }

    public function test_body_peek_is_refused_in_read_only_mode(): void
    {
        [$client] = $this->open(['E002 OK [READ-ONLY]']);
        $client->examine();
        $this->expectException(LogicException::class);
        $client->peekText(1);
    }

    public function test_rejected_login_reports_the_response_code(): void
    {
        [$client] = $this->open(['E002 NO [AUTHENTICATIONFAILED] Invalid credentials']);
        try {
            $client->login('user@example.com', 'synthetic-pw');
            $this->fail('expected failure');
        } catch (MailFailure $e) {
            $this->assertSame(['imap_login', 'imap_no', 'AUTHENTICATIONFAILED'], [$e->failure->stage, $e->failure->kind, $e->failure->code]);
            $this->assertStringNotContainsString('synthetic-pw', json_encode($e->failure->toArray()));
        }
    }

    public function test_non_ascii_password_is_sent_as_a_literal(): void
    {
        [$client, $stream] = $this->open(['+ go ahead', 'E002 OK', '* CAPABILITY IMAP4rev1', 'E003 OK']);
        $client->login('user@example.com', 'pässwörd');
        $this->assertStringContainsString('E002 LOGIN "user@example.com" {'.strlen('pässwörd')."}\r\npässwörd\r\n", $stream->written);
    }

    public function test_quotes_in_passwords_are_escaped(): void
    {
        [$client, $stream] = $this->open(['E002 OK', '* CAPABILITY IMAP4rev1', 'E003 OK']);
        $client->login('user@example.com', 'a"b\\c');
        $this->assertStringContainsString('LOGIN "user@example.com" "a\\"b\\\\c"', $stream->written);
    }

    public function test_finds_the_junk_folder_by_special_use_flag(): void
    {
        [$client] = $this->open([
            '* LIST (\\HasNoChildren) "." "INBOX"',
            '* LIST (\\HasNoChildren \\Junk) "." "INBOX.Werbung"',
            '* LIST (\\HasNoChildren) "." "INBOX.spam"',
            'E002 OK',
        ]);
        $this->assertSame(['INBOX.Werbung'], $client->junkFolders());
    }

    public function test_finds_the_junk_folder_by_name_without_special_use(): void
    {
        [$client] = $this->open([
            '* LIST (\\HasNoChildren) "/" INBOX', '* LIST (\\HasNoChildren) "/" "Junk E-mail"', '* LIST (\\HasNoChildren) "/" "Projects"', 'E002 OK',
        ]);
        $this->assertSame(['Junk E-mail'], $client->junkFolders());
    }

    public function test_monitoring_mailbox_cleanup_deletes_only_given_uids(): void
    {
        [$client, $stream] = $this->open(['E002 OK [READ-WRITE]', 'E003 OK', 'E004 OK']);
        $client->select();
        $client->delete([5, 9]);
        $this->assertStringContainsString('UID STORE 5,9 +FLAGS.SILENT (\\Deleted)', $stream->written);
        $this->assertStringContainsString('UID EXPUNGE 5,9', $stream->written);
    }

    public function test_plain_imap_ports_are_refused(): void
    {
        $client = new ImapClient(new StaticConnector(new ScriptedStream([])));
        $this->expectException(MailFailure::class);
        $client->open(new Endpoint('imap.example.com', 143, 'starttls', 'u', 'p'));
    }
}
