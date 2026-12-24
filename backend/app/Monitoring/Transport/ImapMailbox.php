<?php

namespace App\Monitoring\Transport;

use App\Monitoring\Imap\ImapClient;

final class ImapMailbox implements Mailbox
{
    private ?string $current = null;

    /** @var string[]|null */
    private ?array $junk = null;

    /** @var array<int, string>|null uid => reply headers of recent bounces, read once per session */
    private ?array $bounceHeaders = null;

    /** @var array<string, int[]> folder => UIDs to remove at cleanUp() */
    private array $toDelete = [];

    public function __construct(private readonly ImapClient $client, private readonly bool $writable) {}

    private function open(string $folder): void
    {
        if ($this->current !== $folder) {
            $this->writable ? $this->client->select($folder) : $this->client->examine($folder);
            $this->current = $folder;
        }
    }

    public function findTestMessage(string $testId): ?Found
    {
        $this->junk ??= $this->client->junkFolders();
        foreach (array_merge(['INBOX'], $this->junk) as $i => $folder) {
            $this->open($folder);
            $uids = $this->client->searchTestId($testId);
            if ($uids) {
                if ($this->writable) {
                    $this->toDelete[$folder] = array_merge($this->toDelete[$folder] ?? [], $uids);
                }

                return new Found($folder, $this->client->internalDate($uids[0]), $i > 0);
            }
        }

        return null;
    }

    public function findBounce(string $testId): ?Bounce
    {
        if (! $this->writable) {
            return null; // bounces are only read from the platform's own mailbox
        }
        $this->open('INBOX');
        // A bounce answers our message, so its headers name our Message-ID (see TestMessage).
        // Searching the text alone missed a real Gmail bounce, so that is only the fallback.
        $this->bounceHeaders ??= $this->client->recentBounceHeaders();
        $uids = array_keys(array_filter($this->bounceHeaders, fn (string $h) => stripos($h, "<{$testId}@") !== false));
        foreach ($uids ?: $this->client->searchText($testId) as $uid) {
            $body = $this->client->peekText($uid);
            if (preg_match('/^Action:\s*delayed\b/mi', $body)) {
                continue; // "still trying": not a final answer
            }
            $this->toDelete['INBOX'] = array_merge($this->toDelete['INBOX'] ?? [], [$uid]);

            return Bounce::parse($body);
        }

        return null;
    }

    public function cleanUp(): void
    {
        if (! $this->writable) {
            return;
        }
        foreach ($this->toDelete as $folder => $uids) {
            $this->open($folder);
            $this->client->delete(array_values(array_unique($uids)));
        }
        $this->toDelete = [];
    }

    public function close(): void
    {
        $this->client->logout();
    }
}
