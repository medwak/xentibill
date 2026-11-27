<?php

declare(strict_types=1);

namespace Xentibill\Services\Sms;

use RuntimeException;
use Xentibill\Core\Config;
use Xentibill\Core\Db;
use Xentibill\Core\HttpClient;
use Xentibill\Jobs\Queue;
use Xentibill\Services\TenantSettings;

/** Queues and sends SMS. Drivers: "log" (writes to storage/logs/sms.log) and "africastalking". */
final class SmsService
{
    private Db $db;

    public function __construct(?Db $db = null)
    {
        $this->db = $db ?? Db::get();
    }

    public function queue(int $tenantId, string $phone, string $body): ?int
    {
        $to = normalize_phone($phone);
        if ($to === null) {
            return null;
        }
        $id = $this->db->insert('messages', ['tenant_id' => $tenantId, 'to_phone' => $to, 'body' => $body]);
        Queue::push('send_sms', ['message_id' => $id]);
        return $id;
    }

    public function send(int $messageId): void
    {
        $m = $this->db->one('SELECT * FROM messages WHERE id = :id', ['id' => $messageId]);
        if ($m === null || $m['status'] === 'sent') {
            return;
        }
        $settings = TenantSettings::get((int) $m['tenant_id']);
        $driver = (string) (($settings['sms_driver'] ?? '') ?: Config::get('SMS_DRIVER', 'log'));

        try {
            $ref = match ($driver) {
                'africastalking' => $this->sendAfricasTalking($settings, (string) $m['to_phone'], (string) $m['body']),
                default => $this->sendLog((string) $m['to_phone'], (string) $m['body']),
            };
            $this->db->exec("UPDATE messages SET status = 'sent', sent_at = now(), provider_ref = :r, error = NULL WHERE id = :id", ['r' => $ref, 'id' => $messageId]);
        } catch (\Throwable $e) {
            $this->db->exec("UPDATE messages SET status = 'failed', error = :e WHERE id = :id", ['e' => $e->getMessage(), 'id' => $messageId]);
            throw $e; // let the queue retry
        }
    }

    private function sendLog(string $to, string $body): string
    {
        $dir = XB_ROOT . '/storage/logs';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($dir . '/sms.log', sprintf("[%s] to=%s %s\n", date('c'), $to, $body), FILE_APPEND);
        return 'log';
    }

    /** @param array<string,mixed> $s */
    private function sendAfricasTalking(array $s, string $to, string $body): string
    {
        if (empty($s['sms_username']) || empty($s['sms_api_key'])) {
            throw new RuntimeException("Africa's Talking is not configured");
        }
        $sandbox = $s['sms_username'] === 'sandbox';
        $url = $sandbox
            ? 'https://api.sandbox.africastalking.com/version1/messaging'
            : 'https://api.africastalking.com/version1/messaging';
        $fields = ['username' => $s['sms_username'], 'to' => '+' . $to, 'message' => $body];
        if (!empty($s['sms_sender_id'])) {
            $fields['from'] = $s['sms_sender_id'];
        }
        $r = HttpClient::request('POST', $url, [
            'apiKey' => (string) $s['sms_api_key'],
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
        ], http_build_query($fields));
        $json = json_decode($r['body'], true);
        $recipient = $json['SMSMessageData']['Recipients'][0] ?? null;
        if ($r['status'] >= 300 || !$recipient || !in_array((int) ($recipient['statusCode'] ?? 0), [100, 101, 102], true)) {
            throw new RuntimeException('SMS failed: ' . ($recipient['status'] ?? $r['body']));
        }
        return (string) ($recipient['messageId'] ?? '');
    }
}
