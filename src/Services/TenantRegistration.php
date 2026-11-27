<?php

declare(strict_types=1);

namespace Xentibill\Services;

use InvalidArgumentException;
use Xentibill\Core\Db;

final class TenantRegistration
{
    public function register(string $ispName, string $ownerName, string $email, string $password, ?string $phone = null): int
    {
        $ispName = trim($ispName);
        $ownerName = trim($ownerName);
        $email = strtolower(trim($email));
        if ($ispName === '' || $ownerName === '') {
            throw new InvalidArgumentException('ISP name and your name are required');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter a valid email address');
        }
        if (strlen($password) < 8) {
            throw new InvalidArgumentException('Password must be at least 8 characters');
        }
        $db = Db::get();
        if ($db->value('SELECT 1 FROM users WHERE lower(email) = :e', ['e' => $email])) {
            throw new InvalidArgumentException('An account with that email already exists');
        }
        $slug = $this->uniqueSlug($ispName);

        return $db->transaction(function (Db $db) use ($ispName, $ownerName, $email, $password, $phone, $slug) {
            $tenantId = $db->insert('tenants', [
                'name' => $ispName,
                'slug' => $slug,
                'phone' => normalize_phone($phone),
                'email' => $email,
            ]);
            $userId = $db->insert('users', [
                'tenant_id' => $tenantId,
                'name' => $ownerName,
                'email' => $email,
                'phone' => normalize_phone($phone),
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'role' => 'owner',
            ]);
            TenantSettings::save($tenantId, ['sms_driver' => 'log', 'mpesa_type' => 'paybill']);
            // Starter packages so the portal works on day one; edit or delete them freely.
            $starter = [
                ['1 Hour', 'hotspot', 10, 60, 2048, 2048],
                ['24 Hours', 'hotspot', 50, 1440, 3072, 3072],
                ['7 Days', 'hotspot', 250, 10080, 3072, 3072],
                ['Home 5 Mbps', 'pppoe', 1500, 43200, 5120, 5120],
                ['Home 10 Mbps', 'pppoe', 2500, 43200, 10240, 10240],
            ];
            foreach ($starter as $i => [$name, $type, $price, $mins, $up, $down]) {
                $db->insert('packages', [
                    'tenant_id' => $tenantId,
                    'name' => $name,
                    'service_type' => $type,
                    'price_kes' => $price,
                    'validity_minutes' => $mins,
                    'rate_up_kbps' => $up,
                    'rate_down_kbps' => $down,
                    'sort' => $i,
                ]);
            }
            return $tenantId;
        });
    }

    private function uniqueSlug(string $name): string
    {
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: 'isp';
        $base = substr($base, 0, 40);
        $slug = $base;
        $i = 2;
        while (Db::get()->value('SELECT 1 FROM tenants WHERE slug = :s', ['s' => $slug])) {
            $slug = $base . '-' . $i++;
        }
        return $slug;
    }
}
