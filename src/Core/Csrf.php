<?php

declare(strict_types=1);

namespace Xentibill\Core;

final class Csrf
{
    public static function token(): string
    {
        $token = Session::get('_csrf');
        if (!is_string($token)) {
            $token = bin2hex(random_bytes(32));
            Session::put('_csrf', $token);
        }
        return $token;
    }

    public static function valid(string $token): bool
    {
        $expected = Session::get('_csrf');
        return is_string($expected) && $token !== '' && hash_equals($expected, $token);
    }
}
