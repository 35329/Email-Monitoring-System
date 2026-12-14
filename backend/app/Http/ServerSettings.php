<?php

namespace App\Http;

use App\Support\CredentialCipher;
use App\Support\MailHostname;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validation and storage of the smtp{} / imap{} blocks shared by email accounts and monitoring
 * mailboxes. Ports are an allow-list (SMTP 465/587, IMAP 993) and each port has exactly one
 * encryption mode: there is no plaintext option and no automatic downgrade.
 */
final class ServerSettings
{
    public static function rules(bool $passwordRequired): array
    {
        $rules = [];
        foreach (['smtp', 'imap'] as $p) {
            $rules += [
                $p => ['required', 'array'],
                "{$p}.hostname" => ['required', 'string', 'max:253', new MailHostname],
                "{$p}.port" => ['required', 'integer', Rule::in(array_keys(config("ehm.allowed_ports.{$p}")))],
                "{$p}.encryption" => ['required', Rule::in(['ssl', 'starttls'])],
                "{$p}.username" => ['required', 'string', 'max:191'],
                "{$p}.password" => [$passwordRequired ? 'required' : 'nullable', 'string', 'max:500'],
            ];
        }

        return $rules;
    }

    /** Port/encryption pairs must match: 465 SSL/TLS, 587 STARTTLS, 993 SSL/TLS. */
    public static function checkPorts(array $data): void
    {
        $errors = [];
        foreach (['smtp', 'imap'] as $p) {
            $expected = config("ehm.allowed_ports.{$p}")[$data[$p]['port']] ?? null;
            if ($expected !== null && $expected !== $data[$p]['encryption']) {
                $errors["{$p}.encryption"] = 'Port '.$data[$p]['port'].' uses '.($expected === 'ssl' ? 'SSL/TLS' : 'STARTTLS').'.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Copies validated settings onto the model. A null/empty password keeps the stored one. */
    public static function apply(Model $model, array $data, string $purpose, CredentialCipher $cipher): void
    {
        foreach (['smtp', 'imap'] as $p) {
            $model->{"{$p}_hostname"} = strtolower(rtrim(trim($data[$p]['hostname']), '.'));
            $model->{"{$p}_port"} = (int) $data[$p]['port'];
            $model->{"{$p}_encryption"} = $data[$p]['encryption'];
            $model->{"{$p}_username"} = trim($data[$p]['username']);
            $password = $data[$p]['password'] ?? null;
            if (is_string($password) && $password !== '') {
                $model->{"{$p}_password_enc"} = $cipher->encrypt($password, "{$purpose}.{$p}");
            }
        }
    }
}
