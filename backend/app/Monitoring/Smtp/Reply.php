<?php

namespace App\Monitoring\Smtp;

final class Reply
{
    /** @param string[] $lines text after the code, one per line */
    public function __construct(public readonly int $code, public readonly array $lines) {}

    public function text(): string
    {
        return implode(' ', $this->lines);
    }

    /** RFC 3463 enhanced status code from the last line, e.g. 5.7.8. */
    public function enhanced(): ?string
    {
        $last = $this->lines[count($this->lines) - 1] ?? '';

        return preg_match('/^([245]\.\d{1,3}\.\d{1,3})\b/', $last, $m) ? $m[1] : null;
    }
}
