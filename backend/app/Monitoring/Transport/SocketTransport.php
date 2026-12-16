<?php

namespace App\Monitoring\Transport;

use App\Monitoring\Failure;
use App\Monitoring\Imap\ImapClient;
use App\Monitoring\Net\Connector;
use App\Monitoring\Net\Endpoint;
use App\Monitoring\Smtp\SmtpClient;
use Carbon\CarbonImmutable;

final class SocketTransport implements MailTransport
{
    public function __construct(private readonly Connector $connector, private readonly string $heloName) {}

    public function send(Endpoint $smtp, string $from, string $to, string $message): SendResult
    {
        $started = hrtime(true);
        $client = new SmtpClient($this->connector, $this->heloName);
        try {
            $client->open($smtp);
            $client->authenticate($smtp->username, (string) $smtp->password);
            $reply = $client->send($from, $to, $message);

            return new SendResult((string) $reply->code, $reply->enhanced(), Failure::sanitize($reply->code.' '.$reply->text()),
                $client->tlsInfo(), CarbonImmutable::now('UTC'), (int) ((hrtime(true) - $started) / 1_000_000));
        } finally {
            $client->quit();
        }
    }

    public function verify(Endpoint $smtp, Endpoint $imap): void
    {
        $client = new SmtpClient($this->connector, $this->heloName);
        try {
            $client->open($smtp);
            $client->authenticate($smtp->username, (string) $smtp->password);
        } finally {
            $client->quit();
        }
        $mailbox = new ImapClient($this->connector);
        try {
            $mailbox->open($imap);
            $mailbox->login($imap->username, (string) $imap->password);
            $mailbox->examine('INBOX');
        } finally {
            $mailbox->logout();
        }
    }

    public function saveSentCopy(Endpoint $imap, string $message): void
    {
        $client = new ImapClient($this->connector);
        try {
            $client->open($imap);
            $client->login($imap->username, (string) $imap->password);
            $client->append($client->sentFolder(), $message);
        } finally {
            $client->logout();
        }
    }

    public function openMailbox(Endpoint $imap, bool $writable): Mailbox
    {
        $client = new ImapClient($this->connector);
        try {
            $client->open($imap);
            $client->login($imap->username, (string) $imap->password);
        } catch (\Throwable $e) {
            $client->logout();
            throw $e;
        }

        return new ImapMailbox($client, $writable);
    }
}
