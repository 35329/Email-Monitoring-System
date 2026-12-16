<?php

namespace App\Monitoring\Transport;

use App\Monitoring\MailFailure;
use App\Monitoring\Net\Endpoint;

/** What the worker needs from the network. Real: SocketTransport. Tests: a fake mail world. */
interface MailTransport
{
    /** Logs in and sends one message. @throws MailFailure */
    public function send(Endpoint $smtp, string $from, string $to, string $message): SendResult;

    /** SMTP and IMAP login only; nothing is sent. @throws MailFailure */
    public function verify(Endpoint $smtp, Endpoint $imap): void;

    /**
     * Adds a copy of a message we sent to the account's Sent folder (IMAP APPEND, marked read).
     * Opt-in per account. Never reads, changes or removes existing messages. @throws MailFailure
     */
    public function saveSentCopy(Endpoint $imap, string $message): void;

    /** @throws MailFailure */
    public function openMailbox(Endpoint $imap, bool $writable): Mailbox;
}
