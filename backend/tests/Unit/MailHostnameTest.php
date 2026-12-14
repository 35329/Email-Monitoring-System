<?php

namespace Tests\Unit;

use App\Support\MailHostname;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MailHostnameTest extends TestCase
{
    private function passes(mixed $value): bool
    {
        $ok = true;
        (new MailHostname)->validate('host', $value, function () use (&$ok) {
            $ok = false;
        });

        return $ok;
    }

    public static function valid(): array
    {
        return [['smtp.hostinger.com'], ['mail.example.co.uk'], ['gator4321.hostgator.com'], ['MAIL.Example.COM'], ['mail.xn--80ak6aa92e.com']];
    }

    public static function invalid(): array
    {
        // SSRF guard: IPs, internal names, schemes, ports, paths, single labels.
        return [
            ['127.0.0.1'], ['10.0.0.5'], ['::1'], ['[::1]'], ['localhost'], ['mail.localhost'], ['db.internal'],
            ['printer.local'], ['http://mail.example.com'], ['mail.example.com:465'], ['mail.example.com/x'],
            ['mail'], ['-bad.example.com'], ['mail..example.com'], ['1.2.3.4'], [''], [null], [123],
            ['169.254.169.254'], ['mail.example.test'], ['x.arpa'],
        ];
    }

    #[DataProvider('valid')]
    public function test_accepts_public_names(string $host): void
    {
        $this->assertTrue($this->passes($host));
    }

    #[DataProvider('invalid')]
    public function test_rejects_unsafe_values(mixed $host): void
    {
        $this->assertFalse($this->passes($host));
    }
}
