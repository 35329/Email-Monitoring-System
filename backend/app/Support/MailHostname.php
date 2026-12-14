<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A public mail server name such as mail.example.com. Part of the SSRF guard: no IP literals,
 * no localhost, no internal-only suffixes, no scheme or port. The monitoring engine checks
 * again at connect time that the name resolves only to public addresses.
 */
final class MailHostname implements ValidationRule
{
    private const BLOCKED_SUFFIXES = ['localhost', 'local', 'internal', 'intranet', 'lan', 'home', 'corp', 'arpa', 'test', 'invalid', 'example'];

    public static function valid(mixed $value): bool
    {
        $ok = true;
        (new self)->validate('host', $value, function () use (&$ok) {
            $ok = false;
        });

        return $ok;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $message = 'Enter a server name such as mail.example.com (no http://, no port).';
        if (! is_string($value)) {
            $fail($message);

            return;
        }
        $host = strtolower(rtrim(trim($value), '.'));
        if (strlen($host) > 253 || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $fail($message);

            return;
        }
        $label = '(?!-)[a-z0-9-]{1,63}(?<!-)';
        if (! preg_match("/^{$label}(\\.{$label})+$/", $host)) {
            $fail($message);

            return;
        }
        $tld = substr($host, strrpos($host, '.') + 1);
        if (! preg_match('/^([a-z]{2,63}|xn--[a-z0-9-]{1,59})$/', $tld) || in_array($tld, self::BLOCKED_SUFFIXES, true)) {
            $fail('This server name is not allowed. Use the public name of the mail server.');
        }
    }
}
