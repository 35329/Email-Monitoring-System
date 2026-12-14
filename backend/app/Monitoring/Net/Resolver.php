<?php

namespace App\Monitoring\Net;

class Resolver
{
    /**
     * IPv4 and IPv6 addresses of a host name. Empty when the name does not exist.
     *
     * @return string[]
     */
    public function resolve(string $host): array
    {
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        foreach ($records ?: [] as $r) {
            $ips[] = $r['ip'] ?? $r['ipv6'] ?? null;
        }
        if (! $ips) { // some hosts block dns_get_record; fall back to the system resolver (IPv4)
            $ips = @gethostbynamel($host) ?: [];
        }

        return array_values(array_unique(array_filter($ips)));
    }
}
