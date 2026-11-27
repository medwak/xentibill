<?php

declare(strict_types=1);

namespace Xentibill\Services\Hotspot;

use InvalidArgumentException;
use RuntimeException;
use Xentibill\Core\Db;
use Xentibill\Services\Payments\Daraja;
use Xentibill\Services\Payments\PaymentService;
use Xentibill\Services\TenantSettings;

/** Captive-portal purchases: STK push for a hotspot package, then auto-login when paid. */
final class HotspotService
{
    private Db $db;

    public function __construct(?Db $db = null)
    {
        $this->db = $db ?? Db::get();
    }

    /**
     * @return array{purchase_id:int,payment_id:int}
     */
    public function buy(int $tenantId, ?int $routerId, int $packageId, string $phoneInput, ?string $mac, ?string $ip): array
    {
        $phone = normalize_phone($phoneInput);
        if ($phone === null) {
            throw new InvalidArgumentException('Enter a valid Safaricom number, e.g. 0712345678');
        }
        $pkg = $this->db->one(
            "SELECT * FROM packages WHERE id = :id AND tenant_id = :t AND service_type = 'hotspot' AND active",
            ['id' => $packageId, 't' => $tenantId]
        );
        if ($pkg === null) {
            throw new InvalidArgumentException('Package not available');
        }
        // Abuse control: at most 3 STK requests per phone or MAC per 10 minutes.
        $recent = (int) $this->db->value(
            "SELECT count(*) FROM hotspot_purchases
              WHERE tenant_id = :t AND created_at > now() - interval '10 minutes' AND (phone = :p OR (mac IS NOT NULL AND mac = :m))",
            ['t' => $tenantId, 'p' => $phone, 'm' => (string) $mac]
        );
        if ($recent >= 3) {
            throw new InvalidArgumentException('Too many attempts. Please wait a few minutes and try again.');
        }

        $username = 'H' . random_code(7);
        $password = random_code(6, 'abcdefghjkmnpqrstuvwxyz23456789');
        $purchaseId = $this->db->insert('hotspot_purchases', [
            'tenant_id' => $tenantId,
            'router_id' => $routerId,
            'package_id' => $packageId,
            'phone' => $phone,
            'mac' => $mac ?: null,
            'ip' => $ip ?: null,
            'username' => $username,
            'password' => $password,
        ]);

        $daraja = new Daraja(TenantSettings::get($tenantId));
        try {
            $checkoutId = $daraja->stkPush(
                $phone,
                (int) $pkg['price_kes'],
                'WIFI' . $purchaseId,
                'WiFi ' . $pkg['name'],
                url('/callbacks/mpesa/stk/' . $tenantId . '/' . TenantSettings::callbackToken($tenantId))
            );
        } catch (RuntimeException $e) {
            $this->db->exec("UPDATE hotspot_purchases SET status = 'failed' WHERE id = :id", ['id' => $purchaseId]);
            throw $e;
        }
        $paymentId = (new PaymentService($this->db))->recordStkRequest(
            $tenantId,
            $checkoutId,
            $phone,
            (int) $pkg['price_kes'],
            'WIFI' . $purchaseId,
            null,
            null,
            $purchaseId
        );
        return ['purchase_id' => $purchaseId, 'payment_id' => $paymentId];
    }

    /** @return array<string,mixed>|null */
    public function purchase(int $tenantId, int $purchaseId): ?array
    {
        return $this->db->one(
            'SELECT h.*, p.name AS package_name, pay.failure_reason
               FROM hotspot_purchases h
               JOIN packages p ON p.id = h.package_id
               LEFT JOIN payments pay ON pay.hotspot_purchase_id = h.id
              WHERE h.id = :id AND h.tenant_id = :t
              ORDER BY pay.id DESC LIMIT 1',
            ['id' => $purchaseId, 't' => $tenantId]
        );
    }

    /**
     * Guest lost their session (new device, MAC randomisation): they type the login code from
     * their SMS receipt. Knowing only a phone number is deliberately not enough.
     */
    public function findByLoginCode(int $tenantId, string $code): ?array
    {
        return $this->db->one(
            "SELECT * FROM hotspot_purchases WHERE tenant_id = :t AND username = :c AND status = 'paid' AND expires_at > now()",
            ['t' => $tenantId, 'c' => strtoupper(trim($code))]
        );
    }
}
