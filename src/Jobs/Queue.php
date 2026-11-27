<?php

declare(strict_types=1);

namespace Xentibill\Jobs;

use Xentibill\Core\Db;

/** Durable PostgreSQL-backed job queue. */
final class Queue
{
    /** When true, jobs run immediately in-process (used by tests and the "sync" mode). */
    public static bool $sync = false;

    /** @param array<string,mixed> $payload */
    public static function push(string $type, array $payload = [], int $delaySeconds = 0, string $queue = 'default'): int
    {
        if (self::$sync) {
            Worker::handle($type, $payload);
            return 0;
        }
        return Db::get()->insert('jobs', [
            'queue' => $queue,
            'type' => $type,
            'payload' => json_encode($payload),
            'available_at' => date('c', time() + $delaySeconds),
        ]);
    }

    /** @return array<string,mixed>|null */
    public static function reserve(string $queue = 'default'): ?array
    {
        return Db::get()->transaction(function (Db $db) use ($queue) {
            $job = $db->one(
                "SELECT * FROM jobs
                  WHERE queue = :q AND failed_at IS NULL AND available_at <= now()
                    AND (reserved_at IS NULL OR reserved_at < now() - interval '5 minutes')
                  ORDER BY available_at, id
                  LIMIT 1
                  FOR UPDATE SKIP LOCKED",
                ['q' => $queue]
            );
            if ($job === null) {
                return null;
            }
            $db->exec('UPDATE jobs SET reserved_at = now(), attempts = attempts + 1 WHERE id = :id', ['id' => $job['id']]);
            $job['attempts'] = (int) $job['attempts'] + 1;
            $job['payload'] = json_decode((string) $job['payload'], true) ?: [];
            return $job;
        });
    }

    public static function complete(int $id): void
    {
        Db::get()->exec('DELETE FROM jobs WHERE id = :id', ['id' => $id]);
    }

    /** @param array<string,mixed> $job */
    public static function release(array $job, string $error): void
    {
        $attempts = (int) $job['attempts'];
        if ($attempts >= (int) $job['max_attempts']) {
            Db::get()->exec(
                'UPDATE jobs SET failed_at = now(), reserved_at = NULL, last_error = :e WHERE id = :id',
                ['id' => $job['id'], 'e' => $error]
            );
            return;
        }
        $backoff = min(3600, 10 * (2 ** $attempts)); // 20s, 40s, 80s...
        Db::get()->exec(
            "UPDATE jobs SET reserved_at = NULL, last_error = :e, available_at = now() + make_interval(secs => :b) WHERE id = :id",
            ['id' => $job['id'], 'e' => $error, 'b' => $backoff]
        );
    }
}
