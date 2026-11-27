<?php

declare(strict_types=1);

namespace Xentibill\Jobs;

use Throwable;
use Xentibill\Services\Billing\AccountService;
use Xentibill\Services\Network\CoaService;
use Xentibill\Services\Payments\PaymentService;
use Xentibill\Services\Sms\SmsService;

final class Worker
{
    /** @param array<string,mixed> $payload */
    public static function handle(string $type, array $payload): void
    {
        match ($type) {
            'apply_payment' => (new PaymentService())->apply((int) $payload['payment_id']),
            'send_sms' => (new SmsService())->send((int) $payload['message_id']),
            'disconnect' => (new CoaService())->disconnect((int) $payload['tenant_id'], (string) $payload['username']),
            'renew_account' => (new AccountService())->renew((int) $payload['account_id']),
            default => throw new \InvalidArgumentException("Unknown job type: $type"),
        };
    }

    /** Process jobs until $maxJobs is reached (0 = forever). */
    public static function run(string $queue = 'default', int $maxJobs = 0, bool $stopWhenEmpty = false): int
    {
        $processed = 0;
        while ($maxJobs === 0 || $processed < $maxJobs) {
            $job = Queue::reserve($queue);
            if ($job === null) {
                if ($stopWhenEmpty) {
                    break;
                }
                usleep(500_000);
                continue;
            }
            try {
                self::handle((string) $job['type'], $job['payload']);
                Queue::complete((int) $job['id']);
            } catch (Throwable $e) {
                Queue::release($job, $e::class . ': ' . $e->getMessage());
                fwrite(STDERR, sprintf("[%s] job %d (%s) failed: %s\n", date('c'), $job['id'], $job['type'], $e->getMessage()));
            }
            $processed++;
        }
        return $processed;
    }
}
