<?php

namespace App\Monitoring\Imap;

use App\Monitoring\Failure;
use App\Monitoring\MailFailure;
use App\Monitoring\Net\Connector;
use App\Monitoring\Net\Endpoint;
use App\Monitoring\Net\LineStream;
use App\Monitoring\Net\StreamException;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * Minimal IMAP4rev1 client (RFC 3501), implicit TLS on 993 only.
 *
 * Mailbox safety: employee mailboxes are opened with EXAMINE (read-only, so nothing is marked
 * read), searched on the server by test ID, and only INTERNALDATE of matches is fetched. Message
 * bodies are never downloaded from them. Changing or deleting messages is only possible after
 * select() (read-write), which the engine uses on the monitoring mailbox alone.
 */
final class ImapClient
{
    private ?LineStream $stream = null;

    private int $tag = 0;

    /** @var string[] */
    private array $capabilities = [];

    private bool $writable = false;

    private int $started = 0;

    private ?string $host = null;

    public function __construct(private readonly Connector $connector) {}

    public function open(Endpoint $e): void
    {
        if ($e->encryption !== 'ssl') {
            $this->fail('connect', 'protocol_error', 'IMAP is only used with SSL/TLS on port 993');
        }
        $this->started = hrtime(true);
        $this->host = $e->host;
        $this->stream = $this->connector->connect($e, 'IMAP');
        $greeting = $this->readLine('greeting');
        if (! preg_match('/^\* OK\b/i', $greeting)) {
            $this->fail('greeting', 'protocol_error', $greeting);
        }
        $this->capabilities = $this->capability();
    }

    public function tlsInfo(): ?string
    {
        return $this->stream?->tlsInfo();
    }

    /** @return string[] */
    private function capability(): array
    {
        foreach ($this->run('CAPABILITY', 'capability') as $line) {
            if (preg_match('/^\* CAPABILITY (.+)$/i', $line, $m)) {
                return array_map('strtoupper', preg_split('/\s+/', trim($m[1])) ?: []);
            }
        }

        return [];
    }

    public function login(string $username, #[SensitiveParameter] string $password): void
    {
        if (in_array('LOGINDISABLED', $this->capabilities, true)) {
            $this->fail('imap_login', 'auth_mechanism', 'Server has LOGIN disabled');
        }
        $tag = $this->nextTag();
        $this->write("{$tag} LOGIN ", 'imap_login');
        $this->writeString($username, 'imap_login');
        $this->write(' ', 'imap_login');
        $this->writeString($password, 'imap_login');
        $this->write("\r\n", 'imap_login');
        $this->collect($tag, 'imap_login');
        // Capabilities may change after login.
        $this->capabilities = $this->capability();
    }

    /** Read-only open: nothing in the mailbox can change, not even the \Seen flag. */
    public function examine(string $mailbox = 'INBOX'): void
    {
        $this->run('EXAMINE '.$this->quote($mailbox), 'imap_select');
        $this->writable = false;
    }

    /** Read-write open. Only for the monitoring mailbox, which belongs to the platform. */
    public function select(string $mailbox = 'INBOX'): void
    {
        $this->run('SELECT '.$this->quote($mailbox), 'imap_select');
        $this->writable = true;
    }

    /** Names of spam/junk folders: the \Junk special-use flag, else a name match. */
    public function junkFolders(): array
    {
        $byFlag = [];
        $byName = [];
        foreach ($this->run('LIST "" "*"', 'imap_list') as $line) {
            if (! preg_match('/^\* LIST \(([^)]*)\) (?:NIL|"(?:[^"\\\\]|\\\\.)*") (.+)$/i', $line, $m)) {
                continue;
            }
            $name = $this->unquote(trim($m[2]));
            if (stripos($m[1], '\\Noselect') !== false) {
                continue;
            }
            if (stripos($m[1], '\\Junk') !== false) {
                $byFlag[] = $name;
            } elseif (preg_match('/(^|[.\/])(junk|spam|bulk)( (e-?mail|mail))?$/i', $name)) {
                $byName[] = $name;
            }
        }

        return $byFlag ?: $byName;
    }

    /** The Sent folder: the \Sent special-use flag, else a name match, else "Sent". */
    public function sentFolder(): string
    {
        $byName = null;
        foreach ($this->run('LIST "" "*"', 'imap_list') as $line) {
            if (! preg_match('/^\* LIST \(([^)]*)\) (?:NIL|"(?:[^"\\\\]|\\\\.)*") (.+)$/i', $line, $m) || stripos($m[1], '\\Noselect') !== false) {
                continue;
            }
            $name = $this->unquote(trim($m[2]));
            if (stripos($m[1], '\\Sent') !== false) {
                return $name;
            }
            if ($byName === null && preg_match('/(^|[.\/])sent( (items|mail|messages))?$/i', $name)) {
                $byName = $name;
            }
        }

        return $byName ?? 'Sent';
    }

    /**
     * Adds one new message to a folder, flagged as read (RFC 3501 APPEND). Used only for the
     * opt-in "save a copy in Sent" of our own test message: it cannot touch existing mail.
     */
    public function append(string $folder, string $message): void
    {
        $tag = $this->nextTag();
        $this->write("{$tag} APPEND {$this->quote($folder)} (\\Seen) {".strlen($message)."}\r\n", 'imap_append');
        $cont = $this->readLine('imap_append');
        if (! str_starts_with($cont, '+')) {
            $this->fail('imap_append', 'imap_no', Failure::sanitize($cont));
        }
        $this->write($message."\r\n", 'imap_append');
        $this->collect($tag, 'imap_append');
    }

    /**
     * UIDs of messages carrying our test ID (header, or subject as a fallback for servers
     * that do not index custom headers). The search runs on the server.
     *
     * @return int[]
     */
    public function searchTestId(string $testId): array
    {
        $q = $this->quote($testId);

        // Two plain searches, not one OR: Gmail answers each in under a second but takes
        // 30+ seconds on the combined OR, which runs past the connection timeout.
        return $this->search("HEADER X-EHM-Test-Id {$q}") ?: $this->search("SUBJECT {$q}");
    }

    /** UIDs of messages whose text mentions the test ID (bounces in the monitoring mailbox). */
    public function searchText(string $testId): array
    {
        return $this->search('TEXT '.$this->quote($testId));
    }

    /**
     * Recent mail-system reports ("Address not found" and similar), newest first, with only the
     * two headers that say which message each one answers. Bodies are not read here.
     *
     * @return array<int, string> uid => In-Reply-To and References headers
     */
    public function recentBounceHeaders(int $limit = 50): array
    {
        $this->requireWritable();
        $uids = $this->search('FROM "mailer-daemon"');
        rsort($uids);
        $uids = array_slice($uids, 0, $limit);
        if (! $uids) {
            return [];
        }
        $headers = [];
        $i = 0;
        $lines = $this->run('UID FETCH '.implode(',', $uids).' (BODY.PEEK[HEADER.FIELDS (IN-REPLY-TO REFERENCES)])', 'imap_fetch', $literals);
        foreach ($lines as $line) {
            if (! str_contains($line, '{literal}')) {
                continue;
            }
            $text = $literals[$i++] ?? '';
            if (preg_match('/\bUID (\d+)/i', $line, $m)) {
                $headers[(int) $m[1]] = $text;
            }
        }
        krsort($headers);

        return $headers;
    }

    /** @return int[] */
    private function search(string $criteria): array
    {
        // Only recent mail: test messages are never older than the 24-hour late-arrival window,
        // and an unbounded header search on a large mailbox (Gmail with years of mail) can take
        // longer than the connection timeout. SINCE has day precision, so 2 days covers time zones.
        $since = gmdate('j-M-Y', time() - 2 * 86400);
        foreach ($this->run("UID SEARCH SINCE {$since} {$criteria}", 'imap_search') as $line) {
            if (preg_match('/^\* SEARCH\b(.*)$/i', $line, $m)) {
                return array_map('intval', preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            }
        }

        return [];
    }

    /** When the server received the message (INTERNALDATE). No body, no flags change. */
    public function internalDate(int $uid): ?CarbonImmutable
    {
        foreach ($this->run("UID FETCH {$uid} (INTERNALDATE)", 'imap_fetch') as $line) {
            if (preg_match('/INTERNALDATE "([^"]+)"/i', $line, $m)) {
                $date = CarbonImmutable::createFromFormat('d-M-Y H:i:s O', trim($m[1]));

                return $date ? $date->utc() : null;
            }
        }

        return null;
    }

    /**
     * First 64 KB of a message's text. Monitoring mailbox only (bounce reports). Gmail puts the
     * status code after a long HTML part and an icon, so a few KB are not enough.
     */
    public function peekText(int $uid): string
    {
        $this->requireWritable();
        $this->run("UID FETCH {$uid} (BODY.PEEK[TEXT]<0.65536>)", 'imap_fetch', $literals);

        return implode("\n", $literals); // the text arrives as an IMAP literal
    }

    /** Removes our own test messages. Monitoring mailbox only. */
    public function delete(array $uids): void
    {
        $this->requireWritable();
        if (! $uids) {
            return;
        }
        $set = implode(',', array_map('intval', $uids));
        $this->run("UID STORE {$set} +FLAGS.SILENT (\\Deleted)", 'imap_store');
        if (in_array('UIDPLUS', $this->capabilities, true)) {
            $this->run("UID EXPUNGE {$set}", 'imap_store');
        }
    }

    public function logout(): void
    {
        if ($this->stream) {
            try {
                $this->stream->write($this->nextTag()." LOGOUT\r\n");
            } catch (\Throwable) {
                // best effort
            }
            $this->stream->close();
            $this->stream = null;
        }
    }

    private function requireWritable(): void
    {
        if (! $this->writable) {
            throw new \LogicException('Refusing to read bodies or change messages in a mailbox opened read-only.');
        }
    }

    /** @return string[] untagged lines (literals replaced by a marker, collected in $literals) */
    private function run(string $command, string $stage, ?array &$literals = null): array
    {
        $tag = $this->nextTag();
        $this->write("{$tag} {$command}\r\n", $stage);

        return $this->collect($tag, $stage, $literals);
    }

    private function collect(string $tag, string $stage, ?array &$literals = null): array
    {
        $literals = [];
        $untagged = [];
        for ($i = 0; $i < 100000; $i++) {
            $line = $this->readLine($stage);
            while (preg_match('/\{(\d+)\}$/', $line, $m)) {
                try {
                    $literals[] = $this->stream->read((int) $m[1]);
                } catch (StreamException $x) {
                    $this->fail($stage, $x->kind, null, transient: true);
                }
                $line = substr($line, 0, -strlen($m[0])).'{literal}'.$this->readLine($stage);
            }
            if (str_starts_with($line, $tag.' ')) {
                $rest = substr($line, strlen($tag) + 1);
                if (preg_match('/^OK\b/i', $rest)) {
                    return $untagged;
                }
                $no = preg_match('/^NO\b/i', $rest);
                $code = preg_match('/\[([A-Z-]+)/i', $rest, $c) ? strtoupper($c[1]) : null;
                throw new MailFailure(new Failure('IMAP', $stage, $no ? 'imap_no' : 'imap_bad', $code, null,
                    Failure::sanitize($rest), transient: in_array($code, ['UNAVAILABLE', 'INUSE', 'LIMIT', 'SERVERBUG'], true),
                    tls: $this->stream?->tlsInfo(), durationMs: $this->ms(), host: $this->host));
            }
            if (preg_match('/^\* BYE\b/i', $line)) {
                $this->fail($stage, 'closed', $line, transient: true);
            }
            $untagged[] = $line;
        }
        $this->fail($stage, 'protocol_error', 'Response too long');
    }

    /** Quoted string when plain ASCII, else a synchronizing literal (RFC 3501 4.3). */
    private function writeString(#[SensitiveParameter] string $value, string $stage): void
    {
        if (preg_match('/^[\x20-\x7E]*$/', $value)) {
            $this->write($this->quote($value), $stage);

            return;
        }
        $this->write('{'.strlen($value)."}\r\n", $stage);
        $cont = $this->readLine($stage);
        if (! str_starts_with($cont, '+')) {
            $this->fail($stage, 'protocol_error', 'Server refused literal');
        }
        $this->write($value, $stage);
    }

    private function quote(string $value): string
    {
        return '"'.addcslashes($value, '"\\').'"';
    }

    private function unquote(string $value): string
    {
        return str_starts_with($value, '"') ? stripcslashes(substr($value, 1, -1)) : $value;
    }

    private function nextTag(): string
    {
        return 'E'.str_pad((string) ++$this->tag, 3, '0', STR_PAD_LEFT);
    }

    private function readLine(string $stage): string
    {
        try {
            return $this->stream->readLine();
        } catch (StreamException $x) {
            $this->fail($stage, $x->kind, null, transient: true);
        }
    }

    private function write(#[SensitiveParameter] string $data, string $stage): void
    {
        try {
            $this->stream->write($data);
        } catch (StreamException $x) {
            $this->fail($stage, $x->kind, null, transient: true);
        }
    }

    private function fail(string $stage, string $kind, ?string $detail, bool $transient = false): never
    {
        throw new MailFailure(new Failure('IMAP', $stage, $kind, response: Failure::sanitize($detail), transient: $transient,
            tls: $this->stream?->tlsInfo(), durationMs: $this->ms(), host: $this->host));
    }

    private function ms(): int
    {
        return $this->started ? (int) ((hrtime(true) - $this->started) / 1_000_000) : 0;
    }
}
