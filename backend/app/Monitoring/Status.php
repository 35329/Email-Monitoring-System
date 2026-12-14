<?php

namespace App\Monitoring;

final class Status
{
    /**
     * Overall account health from the two direction statuses (docs/api-contract.md):
     * HEALTHY both pass; FAILED both failed; DEGRADED one failed or delayed; INCONCLUSIVE the
     * platform could not decide; UNKNOWN no usable result yet.
     */
    public static function overall(string $incoming, string $outgoing): string
    {
        $both = [$incoming, $outgoing];
        $count = fn (string $s) => count(array_filter($both, fn ($x) => $x === $s));

        return match (true) {
            $count('PASS') === 2 => 'HEALTHY',
            $count('FAILED') === 2 => 'FAILED',
            $count('FAILED') > 0 || $count('DELAYED') > 0 => 'DEGRADED',
            $count('INCONCLUSIVE') > 0 => 'INCONCLUSIVE',
            $count('NOT_CONFIGURED') > 0 && $count('PASS') > 0 => 'DEGRADED',
            default => 'UNKNOWN',
        };
    }
}
