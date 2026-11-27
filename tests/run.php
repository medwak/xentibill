<?php

declare(strict_types=1);

/*
 * Test runner. Needs a disposable PostgreSQL database; it is wiped on every run.
 *   TEST_DB_NAME=xentibill_test TEST_DB_USER=... TEST_DB_PASS=... php tests/run.php [filter]
 */

putenv('DB_NAME=' . (getenv('TEST_DB_NAME') ?: 'xentibill_test'));
putenv('DB_USER=' . (getenv('TEST_DB_USER') ?: 'xb'));
putenv('DB_PASS=' . (getenv('TEST_DB_PASS') ?: 'xb'));
putenv('DB_HOST=' . (getenv('TEST_DB_HOST') ?: '127.0.0.1'));
putenv('APP_URL=https://billing.example.com');
putenv('APP_KEY=' . base64_encode(str_repeat('k', 32)));
putenv('SMS_DRIVER=log');
putenv('COA_DRIVER=log');
putenv('WG_HUB_PUBLIC_KEY=HUBPUBLICKEYxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx=');
putenv('WG_ENDPOINT=vpn.example.com');

require dirname(__DIR__) . '/src/bootstrap.php';

use Xentibill\Core\Db;
use Xentibill\Core\Migrator;

final class T
{
    public static int $assertions = 0;

    public static function eq(mixed $expected, mixed $actual, string $msg = ''): void
    {
        self::$assertions++;
        if ($expected !== $actual) {
            throw new RuntimeException(($msg ? "$msg: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    public static function true(mixed $cond, string $msg = 'expected true'): void
    {
        self::$assertions++;
        if ($cond !== true) {
            throw new RuntimeException($msg);
        }
    }

    public static function throws(callable $fn, string $contains = ''): void
    {
        self::$assertions++;
        try {
            $fn();
        } catch (Throwable $e) {
            if ($contains !== '' && !str_contains($e->getMessage(), $contains)) {
                throw new RuntimeException("Exception message '{$e->getMessage()}' does not contain '$contains'");
            }
            return;
        }
        throw new RuntimeException('Expected an exception');
    }
}

function fresh_db(): Db
{
    Db::reset();
    $db = Db::get();
    $db->pdo()->exec('DROP SCHEMA public CASCADE; CREATE SCHEMA public;');
    (new Migrator($db, XB_ROOT . '/database/migrations'))->migrate();
    return $db;
}

$filter = $argv[1] ?? '';
$files = glob(__DIR__ . '/*Test.php') ?: [];
sort($files);
$passed = 0;
$failed = [];
foreach ($files as $file) {
    /** @var array<string,callable> $tests */
    $tests = require $file;
    foreach ($tests as $name => $test) {
        $label = basename($file, '.php') . ' :: ' . $name;
        if ($filter !== '' && !str_contains($label, $filter)) {
            continue;
        }
        try {
            fresh_db();
            Xentibill\Jobs\Queue::$sync = true;
            Xentibill\Core\HttpClient::fake(null);
            $test();
            $passed++;
            echo "  \033[32m✓\033[0m $label\n";
        } catch (Throwable $e) {
            $failed[] = $label;
            echo "  \033[31m✗ $label\033[0m\n    " . $e->getMessage() . "\n    at " . $e->getFile() . ':' . $e->getLine() . "\n";
        }
    }
}
printf("\n%d passed, %d failed, %d assertions\n", $passed, count($failed), T::$assertions);
exit($failed ? 1 : 0);
