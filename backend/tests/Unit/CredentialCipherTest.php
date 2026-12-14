<?php

namespace Tests\Unit;

use App\Support\CredentialCipher;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CredentialCipherTest extends TestCase
{
    public function test_round_trip_and_random_nonce(): void
    {
        $cipher = new CredentialCipher(CredentialCipher::generateKey());
        $a = $cipher->encrypt('synthetic-secret', 'email_account.smtp');
        $b = $cipher->encrypt('synthetic-secret', 'email_account.smtp');

        $this->assertStringStartsWith('v1:', $a);
        $this->assertNotSame($a, $b);
        $this->assertStringNotContainsString('synthetic-secret', $a);
        $this->assertSame('synthetic-secret', $cipher->decrypt($a, 'email_account.smtp'));
    }

    public function test_ciphertext_is_bound_to_its_column(): void
    {
        $cipher = new CredentialCipher(CredentialCipher::generateKey());
        $value = $cipher->encrypt('synthetic-secret', 'email_account.smtp');

        $this->expectException(RuntimeException::class);
        $cipher->decrypt($value, 'email_account.imap');
    }

    public function test_wrong_key_fails_without_leaking_the_value(): void
    {
        $value = (new CredentialCipher(CredentialCipher::generateKey()))->encrypt('synthetic-secret', 'p');
        try {
            (new CredentialCipher(CredentialCipher::generateKey()))->decrypt($value, 'p');
            $this->fail('decrypt should fail');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('synthetic-secret', $e->getMessage());
            $this->assertStringNotContainsString($value, $e->getMessage());
        }
    }

    public function test_missing_or_short_key_is_rejected(): void
    {
        foreach ([null, '', base64_encode('too-short')] as $key) {
            try {
                new CredentialCipher($key);
                $this->fail('key should be rejected');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('EHM_CREDENTIAL_KEY', $e->getMessage());
            }
        }
    }
}
