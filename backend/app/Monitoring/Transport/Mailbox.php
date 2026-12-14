<?php

namespace App\Monitoring\Transport;

use App\Monitoring\MailFailure;

interface Mailbox
{
    /** Looks in the inbox, then spam/junk folders. @throws MailFailure */
    public function findTestMessage(string $testId): ?Found;

    /** A bounce mentioning the test ID (monitoring mailbox only). @throws MailFailure */
    public function findBounce(string $testId): ?Bounce;

    /** Removes the test messages and bounces found so far (monitoring mailbox only). */
    public function cleanUp(): void;

    public function close(): void;
}
