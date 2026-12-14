<?php

namespace Tests\Fakes;

use App\Monitoring\Transport\Bounce;
use App\Monitoring\Transport\Found;
use App\Monitoring\Transport\Mailbox;
use LogicException;

final class FakeMailbox implements Mailbox
{
    /** @var list<int> indexes into the user's mail marked for deletion */
    private array $marked = [];

    public function __construct(private readonly FakeMailTransport $world, private readonly string $user, private readonly bool $writable) {}

    public function findTestMessage(string $testId): ?Found
    {
        foreach ($this->world->mail[$this->user] ?? [] as $i => $msg) {
            if ($msg['bounce'] === null && $msg['test_id'] === $testId) {
                if ($this->writable) {
                    $this->marked[] = $i;
                }

                return new Found($msg['folder'], $msg['received_at'], $msg['folder'] !== 'INBOX');
            }
        }

        return null;
    }

    public function findBounce(string $testId): ?Bounce
    {
        if (! $this->writable) {
            throw new LogicException('Bounce bodies must never be read from an employee mailbox.');
        }
        foreach ($this->world->mail[$this->user] ?? [] as $i => $msg) {
            if ($msg['bounce'] !== null && $msg['test_id'] === $testId) {
                $this->marked[] = $i;

                return Bounce::parse($msg['bounce']);
            }
        }

        return null;
    }

    public function cleanUp(): void
    {
        if (! $this->writable) {
            return;
        }
        foreach (array_unique($this->marked) as $i) {
            $this->world->deleted[] = ['user' => $this->user, 'test_id' => $this->world->mail[$this->user][$i]['test_id']];
            unset($this->world->mail[$this->user][$i]);
        }
        $this->marked = [];
    }

    public function close(): void {}
}
