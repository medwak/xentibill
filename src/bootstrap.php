<?php

declare(strict_types=1);

/*
 * Boots the app without requiring Composer: if vendor/autoload.php exists it is used,
 * otherwise a small PSR-4 autoloader maps Xentibill\ to src/.
 */

define('XB_ROOT', dirname(__DIR__));

if (is_file(XB_ROOT . '/vendor/autoload.php')) {
    require XB_ROOT . '/vendor/autoload.php';
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Xentibill\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $file = XB_ROOT . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    });
}

require XB_ROOT . '/src/helpers.php';

Xentibill\Core\Config::load(XB_ROOT . '/.env');
date_default_timezone_set(Xentibill\Core\Config::get('APP_TIMEZONE', 'Africa/Nairobi'));
