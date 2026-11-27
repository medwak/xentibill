<?php

declare(strict_types=1);

namespace Xentibill\Services\Hotspot;

use InvalidArgumentException;
use Xentibill\Core\Db;

final class VoucherService
{
    private Db $db;

    public function __construct(?Db $db = null)
    {
        $this->db = $db ?? Db::get();
    }

    /** Generate a batch of unique codes. Validity starts at first login (RADIUS accounting start). */
    public function generate(int $tenantId, int $packageId, int $quantity, string $prefix = '', int $length = 6, ?int $userId = null, ?string $note = null): int
    {
        if ($quantity < 1 || $quantity > 1000) {
            throw new InvalidArgumentException('Quantity must be between 1 and 1000');
        }
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $prefix) ?? '');
        if (strlen($prefix) > 4) {
            throw new InvalidArgumentException('Prefix can be at most 4 characters');
        }
        $length = max(5, min(10, $length));
        $pkg = $this->db->one("SELECT id FROM packages WHERE id = :id AND tenant_id = :t AND service_type = 'hotspot'", ['id' => $packageId, 't' => $tenantId]);
        if ($pkg === null) {
            throw new InvalidArgumentException('Choose a hotspot package');
        }

        return $this->db->transaction(function (Db $db) use ($tenantId, $packageId, $quantity, $prefix, $length, $userId, $note) {
            $batchId = $db->insert('voucher_batches', [
                'tenant_id' => $tenantId,
                'package_id' => $packageId,
                'quantity' => $quantity,
                'prefix' => $prefix,
                'note' => $note,
                'created_by' => $userId,
            ]);
            $made = 0;
            $attempts = 0;
            while ($made < $quantity) {
                if (++$attempts > $quantity * 20) {
                    throw new \RuntimeException('Could not generate enough unique codes; use a longer code length');
                }
                $code = $prefix . random_code($length);
                // Must not collide with any RADIUS username in this tenant.
                $clash = $db->value(
                    'SELECT EXISTS (SELECT 1 FROM service_accounts WHERE tenant_id = :t AND upper(username) = :c)
                         OR EXISTS (SELECT 1 FROM hotspot_purchases WHERE tenant_id = :t AND upper(username) = :c)',
                    ['t' => $tenantId, 'c' => $code]
                );
                if ($clash) {
                    continue;
                }
                $made += $db->exec(
                    'INSERT INTO vouchers (tenant_id, batch_id, package_id, code) VALUES (:t, :b, :p, :c) ON CONFLICT (tenant_id, code) DO NOTHING',
                    ['t' => $tenantId, 'b' => $batchId, 'p' => $packageId, 'c' => $code]
                );
            }
            return $batchId;
        });
    }

    /** @return array<string,mixed>|null usable voucher (unused, or active and not yet expired) */
    public function findUsable(int $tenantId, string $code): ?array
    {
        return $this->db->one(
            "SELECT v.*, p.name AS package_name, p.validity_minutes
               FROM vouchers v JOIN packages p ON p.id = v.package_id
              WHERE v.tenant_id = :t AND v.code = :c
                AND (v.status = 'unused' OR (v.status = 'active' AND v.expires_at > now()))",
            ['t' => $tenantId, 'c' => strtoupper(trim($code))]
        );
    }
}
