<?php

namespace Tests\Unit;

use App\Monitoring\MailFailure;
use App\Monitoring\Net\Connector;
use App\Monitoring\Net\Endpoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\StaticResolver;

/** The SSRF guard runs before any connection is attempted, so these tests use no network. */
class ConnectorTest extends TestCase
{
    public static function blocked(): array
    {
        return [
            'private 10/8' => [['10.0.0.5']], 'private 192.168' => [['192.168.1.10']], 'loopback' => [['127.0.0.1']],
            'link-local / cloud metadata' => [['169.254.169.254']], 'ipv6 loopback' => [['::1']], 'ipv6 unique local' => [['fd00::1']],
            'one public, one private' => [['93.184.216.34', '10.1.1.1']], 'unspecified' => [['0.0.0.0']],
        ];
    }

    #[DataProvider('blocked')]
    public function test_blocks_names_that_resolve_to_internal_addresses(array $ips): void
    {
        $connector = new Connector(new StaticResolver($ips));
        try {
            $connector->connect(new Endpoint('mail.example.com', 465, 'ssl', 'u', 'p'), 'SMTP');
            $this->fail('expected failure');
        } catch (MailFailure $e) {
            $this->assertSame('private_address', $e->failure->kind);
        }
    }

    public function test_unknown_name_is_a_dns_failure(): void
    {
        try {
            (new Connector(new StaticResolver([])))->connect(new Endpoint('nope.example.com', 993, 'ssl', 'u', 'p'), 'IMAP');
            $this->fail('expected failure');
        } catch (MailFailure $e) {
            $this->assertSame(['DNS', 'dns_nxdomain'], [$e->failure->protocol, $e->failure->kind]);
        }
    }

    public function test_tls_options_always_verify(): void
    {
        $o = Connector::tlsOptions('smtp.example.com', null);
        $this->assertTrue($o['verify_peer']);
        $this->assertTrue($o['verify_peer_name']);
        $this->assertFalse($o['allow_self_signed']);
        $this->assertSame('smtp.example.com', $o['peer_name']);
        $this->assertSame(STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, $o['crypto_method']);
    }
}
