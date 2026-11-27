<?php

declare(strict_types=1);

namespace Xentibill\Core;

use RuntimeException;

/** Authenticated symmetric encryption (libsodium secretbox) for secrets stored in the database. */
final class Crypto
{
    private static function key(): string
    {
        $key = base64_decode((string) Config::get('APP_KEY', ''), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('APP_KEY is missing or invalid. Run: php bin/xentibill key:generate');
        }
        return $key;
    }

    public static function generateKey(): string
    {
        return base64_encode(sodium_crypto_secretbox_keygen());
    }

    public static function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    public static function decrypt(?string $cipher): ?string
    {
        if ($cipher === null || $cipher === '') {
            return null;
        }
        $raw = base64_decode($cipher, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('Corrupt ciphertext');
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::key()
        );
        if ($plain === false) {
            throw new RuntimeException('Unable to decrypt (wrong APP_KEY?)');
        }
        return $plain;
    }

    /** @param array<string,mixed> $data */
    public static function encryptJson(array $data): string
    {
        return self::encrypt(json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** @return array<string,mixed> */
    public static function decryptJson(?string $cipher): array
    {
        $plain = self::decrypt($cipher);
        return $plain === null ? [] : (array) json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
    }
}
