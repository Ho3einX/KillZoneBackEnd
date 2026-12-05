<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Symmetric encryption for sensitive values at rest (bank card numbers,
 * secret settings) using libsodium secretbox with a key derived from app.key.
 */
final class Crypto
{
    private string $key;

    public function __construct(string $appKey)
    {
        $raw = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7), true) : $appKey;
        if ($raw === false || strlen($raw) < 32) {
            throw new \RuntimeException('app.key must be at least 32 bytes (use base64:...)');
        }
        $this->key = hash_hmac('sha256', 'kz-enc-v1', $raw, true);
    }

    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    public function decrypt(?string $cipher): ?string
    {
        if ($cipher === null || !str_starts_with($cipher, 'v1:')) {
            return null;
        }
        $raw = base64_decode(substr($cipher, 3), true);
        if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key
        );
        return $plain === false ? null : $plain;
    }

    /** Keyed hash for lookups (e.g. duplicate card / receipt detection) without storing plaintext. */
    public function hmac(string $value, string $purpose): string
    {
        return hash_hmac('sha256', $value, $this->key . $purpose);
    }
}
