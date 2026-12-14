<?php

namespace App\Monitoring;

use RuntimeException;

/** Thrown by the mail clients. The message is safe to log: it never includes credentials. */
final class MailFailure extends RuntimeException
{
    public function __construct(public readonly Failure $failure)
    {
        parent::__construct("{$failure->protocol} {$failure->stage}: {$failure->kind}".($failure->code ? " {$failure->code}" : ''));
    }
}
