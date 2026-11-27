<?php

declare(strict_types=1);

namespace Xentibill\Core;

final class Session
{
    /** @var array<string,mixed> In-memory store used by CLI and tests. */
    private static array $memory = [];

    private static function &store(): array
    {
        if (PHP_SAPI === 'cli') {
            return self::$memory;
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_name('xb_session');
            session_set_cookie_params([
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => str_starts_with((string) Config::get('APP_URL', ''), 'https://'),
            ]);
            session_start();
        }
        return $_SESSION;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::store()[$key] ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        $s = &self::store();
        $s[$key] = $value;
    }

    public static function forget(string $key): void
    {
        $s = &self::store();
        unset($s[$key]);
    }

    public static function flash(string $type, string $message): void
    {
        $s = &self::store();
        $s['_flash'][] = ['type' => $type, 'message' => $message];
    }

    /** @return list<array{type:string,message:string}> */
    public static function pullFlash(): array
    {
        $s = &self::store();
        $flash = $s['_flash'] ?? [];
        unset($s['_flash']);
        return $flash;
    }

    public static function regenerate(): void
    {
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function destroy(): void
    {
        if (PHP_SAPI === 'cli') {
            self::$memory = [];
            return;
        }
        self::store();
        $_SESSION = [];
        session_destroy();
    }
}
