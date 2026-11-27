<?php

declare(strict_types=1);

namespace Xentibill\Services;

use Xentibill\Core\Crypto;
use Xentibill\Core\Db;

/**
 * Per-tenant secrets (M-Pesa Daraja + SMS credentials), stored encrypted.
 *
 * Keys:
 *  mpesa_type (paybill|till), mpesa_shortcode, mpesa_till, mpesa_passkey,
 *  mpesa_consumer_key, mpesa_consumer_secret, mpesa_callback_token,
 *  sms_driver (log|africastalking), sms_username, sms_api_key, sms_sender_id,
 *  c2b_validate_accounts
 */
final class TenantSettings
{
    /** @return array<string,mixed> */
    public static function get(int $tenantId): array
    {
        $enc = Db::get()->value('SELECT settings_enc FROM tenants WHERE id = :id', ['id' => $tenantId]);
        return Crypto::decryptJson(is_string($enc) ? $enc : null);
    }

    /** @param array<string,mixed> $values merged over the current settings */
    public static function save(int $tenantId, array $values): void
    {
        $current = self::get($tenantId);
        foreach ($values as $k => $v) {
            // Blank secret fields in a form mean "keep the existing value".
            $isSecret = str_contains($k, 'secret') || str_contains($k, 'passkey') || str_contains($k, 'api_key');
            if ($v === '' && $isSecret) {
                continue;
            }
            $current[$k] = $v;
        }
        if (empty($current['mpesa_callback_token'])) {
            $current['mpesa_callback_token'] = bin2hex(random_bytes(16));
        }
        Db::get()->exec('UPDATE tenants SET settings_enc = :s WHERE id = :id', ['s' => Crypto::encryptJson($current), 'id' => $tenantId]);
    }

    public static function callbackToken(int $tenantId): string
    {
        $s = self::get($tenantId);
        if (empty($s['mpesa_callback_token'])) {
            self::save($tenantId, []);
            $s = self::get($tenantId);
        }
        return (string) $s['mpesa_callback_token'];
    }
}
