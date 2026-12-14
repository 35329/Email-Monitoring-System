<?php

namespace App\Monitoring;

use Carbon\CarbonImmutable;

/**
 * The test email. Plain text, ASCII only, with the test ID in a header and the subject so the
 * receiving side can find it by an IMAP search. Auto-reply suppression headers keep vacation
 * responders quiet.
 */
final class TestMessage
{
    public static function newTestId(string $direction, int $accountId, CarbonImmutable $now): string
    {
        return ($direction === 'outgoing' ? 'OUT' : 'IN').'-'.$accountId.'-'.$now->format('Ymd').'-'.bin2hex(random_bytes(5));
    }

    public static function build(string $testId, string $from, string $to, string $direction, CarbonImmutable $now): string
    {
        $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
        $headers = [
            'From' => "Email Health Monitor <{$from}>",
            'To' => "<{$to}>",
            'Subject' => "Email Health Monitor test {$testId}",
            'Date' => $now->format('D, d M Y H:i:s O'),
            'Message-ID' => '<'.strtolower($testId).'@'.$domain.'>',
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=us-ascii',
            'Content-Transfer-Encoding' => '7bit',
            'X-EHM-Test-Id' => $testId,
            'Auto-Submitted' => 'auto-generated',
            'X-Auto-Response-Suppress' => 'All',
            'Precedence' => 'bulk',
        ];
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.str_replace(["\r", "\n"], '', $value);
        }
        $what = $direction === 'outgoing' ? 'sending from this mailbox' : 'receiving into this mailbox';

        return implode("\r\n", $lines)."\r\n\r\n"
            ."This is an automated delivery test ({$what}) by Email Health Monitor.\r\n"
            ."Test ID: {$testId}\r\n"
            ."No action is needed. You can delete this message.\r\n";
    }
}
