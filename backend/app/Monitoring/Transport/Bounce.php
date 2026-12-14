<?php

namespace App\Monitoring\Transport;

use App\Monitoring\Failure;

final class Bounce
{
    public function __construct(public readonly ?string $code, public readonly ?string $enhanced, public readonly ?string $text) {}

    /** Pulls the SMTP code, enhanced status and reason out of a bounce report's text. */
    public static function parse(string $body): self
    {
        $enhanced = preg_match('/^Status:\s*([245]\.\d{1,3}\.\d{1,3})/mi', $body, $m) ? $m[1] : null;
        $diag = preg_match('/^Diagnostic-Code:\s*(?:smtp;\s*)?(.+)$/mi', $body, $m) ? trim($m[1]) : null;
        $code = null;
        if (preg_match('/\b([45]\d\d)[ -]([245]\.\d{1,3}\.\d{1,3})\b/', $diag ?? $body, $m)) {
            $code = $m[1];
            $enhanced ??= $m[2];
        } elseif ($diag && preg_match('/\b([45]\d\d)\b/', $diag, $m)) {
            $code = $m[1];
        }

        return new self($code, $enhanced, Failure::sanitize($diag));
    }
}
