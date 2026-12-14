<?php

namespace App\Support;

use RuntimeException;
use SensitiveParameter;

/**
 * Encrypts saved SMTP/IMAP passwords with XChaCha20-Poly1305 (libsodium).
 *
 * The 32-byte key comes from EHM_CREDENTIAL_KEY (environment, never the database). Stored form:
 * "v1:" . base64(nonce || ciphertext). The purpose string (e.g. "email_account.smtp") is bound
 * as associated data, so a ciphertext copied into another column fails to decrypt.
 *
 * Decrypted values are only ever handed to the SMTP/IMAP clients. They are never logged,
 * returned by the API, or put in exception messages.
 */
final class CredentialCipher
{
    private const VERSION = 'v1';

    private string $key;

    public function __construct(#[SensitiveParameter] ?string $base64Key)
    {
        if (! function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
            throw new RuntimeException('The PHP sodium extension is required for credential encryption.');
        }
        $key = $base64Key === null ? false : base64_decode($base64Key, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new RuntimeException('EHM_CREDENTIAL_KEY is missing or invalid. Generate one with: php artisan ehm:credential-key');
        }
        $this->key = $key;
    }

    public static function generateKey(): string
    {
        return base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_keygen());
    }

    public function encrypt(#[SensitiveParameter] string $plaintext, string $purpose): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $purpose, $nonce, $this->key);

        return self::VERSION.':'.base64_encode($nonce.$cipher);
    }

    public function decrypt(string $stored, string $purpose): string
    {
        [$version, $payload] = array_pad(explode(':', $stored, 2), 2, '');
        $raw = base64_decode($payload, true);
        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($version !== self::VERSION || $raw === false || strlen($raw) <= $nonceLength) {
            throw new RuntimeException('Stored credential has an unknown format.');
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($raw, $nonceLength), $purpose, substr($raw, 0, $nonceLength), $this->key,
        );
        if ($plain === false) {
            // Wrong key, tampered value, or wrong column. The message never includes the value.
            throw new RuntimeException('Stored credential could not be decrypted (wrong EHM_CREDENTIAL_KEY?).');
        }

        return $plain;
    }
}
