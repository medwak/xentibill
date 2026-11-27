<?php

declare(strict_types=1);

namespace Xentibill\Services\Billing;

use InvalidArgumentException;
use Xentibill\Core\Db;
use Xentibill\Jobs\Queue;
use Xentibill\Services\Sms\SmsService;

/**
 * Service accounts (PPPoE / hotspot users with a subscription): create, renew from wallet,
 * suspend, extend, change package. RADIUS picks up every change instantly through the
 * radius_* views; we only need to kick live sessions when access should drop or change.
 */
final class AccountService
{
    private Db $db;

    public function __construct(?Db $db = null)
    {
        $this->db = $db ?? Db::get();
    }

    /**
     * @param array{subscriber_id:int,package_id:int,username?:string,password?:string,router_id?:?int,mac?:?string,static_ip?:?string,auto_renew?:bool} $data
     */
    public function create(int $tenantId, array $data): int
    {
        $package = $this->db->one('SELECT * FROM packages WHERE id = :id AND tenant_id = :t', ['id' => $data['package_id'], 't' => $tenantId]);
        if ($package === null) {
            throw new InvalidArgumentException('Package not found');
        }
        $sub = $this->db->one('SELECT * FROM subscribers WHERE id = :id AND tenant_id = :t', ['id' => $data['subscriber_id'], 't' => $tenantId]);
        if ($sub === null) {
            throw new InvalidArgumentException('Subscriber not found');
        }
        $username = trim((string) ($data['username'] ?? '')) ?: strtolower((string) $sub['account_no']);
        if (!preg_match('/^[A-Za-z0-9._@-]{3,64}$/', $username)) {
            throw new InvalidArgumentException('Username may only contain letters, digits, . _ @ - (3–64 chars)');
        }
        if ($this->usernameTaken($tenantId, $username)) {
            throw new InvalidArgumentException("Username \"$username\" is already in use");
        }
        $password = trim((string) ($data['password'] ?? '')) ?: random_code(8, 'abcdefghjkmnpqrstuvwxyz23456789');

        return $this->db->insert('service_accounts', [
            'tenant_id' => $tenantId,
            'subscriber_id' => (int) $sub['id'],
            'package_id' => (int) $package['id'],
            'router_id' => $data['router_id'] ?? null,
            'service_type' => $package['service_type'],
            'username' => $username,
            'password' => $password,
            'mac' => ($data['mac'] ?? '') ?: null,
            'static_ip' => ($data['static_ip'] ?? '') ?: null,
            'status' => 'expired',
            'auto_renew' => $data['auto_renew'] ?? true,
        ]);
    }

    public function usernameTaken(int $tenantId, string $username, ?int $exceptAccountId = null): bool
    {
        return (bool) $this->db->value(
            'SELECT EXISTS (SELECT 1 FROM service_accounts WHERE tenant_id = :t AND username = :u AND id <> :x)
                 OR EXISTS (SELECT 1 FROM vouchers WHERE tenant_id = :t AND code = :u)
                 OR EXISTS (SELECT 1 FROM hotspot_purchases WHERE tenant_id = :t AND username = :u)',
            ['t' => $tenantId, 'u' => $username, 'x' => $exceptAccountId ?? 0]
        );
    }

    /**
     * Charge one period of the account's package from the subscriber's wallet and extend expiry.
     * Paid-up accounts are extended from their current expiry; lapsed ones from now.
     * Returns false (and changes nothing) if the wallet does not cover the price.
     */
    public function renew(int $accountId, bool $notify = true): bool
    {
        $result = $this->db->transaction(function (Db $db) use ($accountId) {
            $acc = $db->one(
                'SELECT sa.*, p.price_kes, p.validity_minutes, p.name AS package_name
                   FROM service_accounts sa JOIN packages p ON p.id = sa.package_id
                  WHERE sa.id = :id FOR UPDATE OF sa',
                ['id' => $accountId]
            );
            if ($acc === null || $acc['status'] === 'suspended') {
                return null;
            }
            $this->ensureWallet((int) $acc['subscriber_id'], (int) $acc['tenant_id']);
            $balance = (int) $db->value('SELECT balance_kes FROM wallets WHERE subscriber_id = :s FOR UPDATE', ['s' => $acc['subscriber_id']]);
            $price = (int) $acc['price_kes'];
            if ($balance < $price) {
                return null;
            }

            $wasActive = $acc['status'] === 'active' && $acc['expires_at'] !== null && strtotime((string) $acc['expires_at']) > time();
            $start = $wasActive ? (string) $acc['expires_at'] : date('c');
            $newExpiry = $db->value(
                'SELECT (:s::timestamptz + make_interval(mins => :m))::text',
                ['s' => $start, 'm' => (int) $acc['validity_minutes']]
            );

            $newBalance = $balance - $price;
            $db->exec('UPDATE wallets SET balance_kes = :b WHERE subscriber_id = :s', ['b' => $newBalance, 's' => $acc['subscriber_id']]);
            $db->insert('wallet_ledger', [
                'tenant_id' => $acc['tenant_id'],
                'subscriber_id' => $acc['subscriber_id'],
                'amount_kes' => -$price,
                'kind' => 'renewal',
                'service_account_id' => $acc['id'],
                'balance_after' => $newBalance,
                'note' => 'Renewal: ' . $acc['package_name'],
            ]);
            $db->insert('invoices', [
                'tenant_id' => $acc['tenant_id'],
                'subscriber_id' => $acc['subscriber_id'],
                'service_account_id' => $acc['id'],
                'package_id' => $acc['package_id'],
                'amount_kes' => $price,
                'period_start' => $start,
                'period_end' => $newExpiry,
                'status' => 'paid',
            ]);
            $db->exec(
                "UPDATE service_accounts
                    SET status = 'active', expires_at = :e, reminders_sent = '[]',
                        fup_active = CASE WHEN :was THEN fup_active ELSE false END,
                        period_started_at = CASE WHEN :was THEN period_started_at ELSE now() END
                  WHERE id = :id",
                ['e' => $newExpiry, 'id' => $acc['id'], 'was' => $wasActive]
            );
            return ['acc' => $acc, 'expires' => $newExpiry];
        });

        if ($result === null) {
            return false;
        }
        if ($notify) {
            $acc = $result['acc'];
            $phone = $this->db->value('SELECT phone FROM subscribers WHERE id = :id', ['id' => $acc['subscriber_id']]);
            if ($phone) {
                (new SmsService())->queue((int) $acc['tenant_id'], (string) $phone, sprintf(
                    'Your %s plan (%s) is active until %s. Thank you.',
                    $acc['package_name'],
                    $acc['username'],
                    fmt_dt((string) $result['expires'])
                ));
            }
        }
        return true;
    }

    public function suspend(int $tenantId, int $accountId): void
    {
        $acc = $this->find($tenantId, $accountId);
        $this->db->exec("UPDATE service_accounts SET status = 'suspended' WHERE id = :id", ['id' => $accountId]);
        Queue::push('disconnect', ['tenant_id' => $tenantId, 'username' => $acc['username']]);
    }

    public function unsuspend(int $tenantId, int $accountId): void
    {
        $acc = $this->find($tenantId, $accountId);
        $status = $acc['expires_at'] !== null && strtotime((string) $acc['expires_at']) > time() ? 'active' : 'expired';
        $this->db->exec('UPDATE service_accounts SET status = :s WHERE id = :id', ['s' => $status, 'id' => $accountId]);
    }

    /** Free extension by staff (compensation for downtime etc.). */
    public function extend(int $tenantId, int $accountId, int $minutes): void
    {
        $acc = $this->find($tenantId, $accountId);
        $this->db->exec(
            "UPDATE service_accounts
                SET expires_at = GREATEST(COALESCE(expires_at, now()), now()) + make_interval(mins => :m),
                    status = CASE WHEN status = 'suspended' THEN status ELSE 'active' END,
                    period_started_at = COALESCE(period_started_at, now())
              WHERE id = :id",
            ['m' => $minutes, 'id' => $acc['id']]
        );
    }

    /** Switch package; the user is disconnected so they re-authenticate with the new speed. */
    public function changePackage(int $tenantId, int $accountId, int $packageId): void
    {
        $acc = $this->find($tenantId, $accountId);
        $pkg = $this->db->one('SELECT id, service_type FROM packages WHERE id = :id AND tenant_id = :t', ['id' => $packageId, 't' => $tenantId]);
        if ($pkg === null || $pkg['service_type'] !== $acc['service_type']) {
            throw new InvalidArgumentException('Choose a package of the same service type');
        }
        $this->db->exec('UPDATE service_accounts SET package_id = :p, fup_active = false WHERE id = :id', ['p' => $packageId, 'id' => $accountId]);
        Queue::push('disconnect', ['tenant_id' => $tenantId, 'username' => $acc['username']]);
    }

    /** @return array<string,mixed> */
    public function find(int $tenantId, int $accountId): array
    {
        $acc = $this->db->one('SELECT * FROM service_accounts WHERE id = :id AND tenant_id = :t', ['id' => $accountId, 't' => $tenantId]);
        if ($acc === null) {
            throw new InvalidArgumentException('Account not found');
        }
        return $acc;
    }

    public function ensureWallet(int $subscriberId, int $tenantId): void
    {
        $this->db->exec(
            'INSERT INTO wallets (subscriber_id, tenant_id, balance_kes) VALUES (:s, :t, 0) ON CONFLICT (subscriber_id) DO NOTHING',
            ['s' => $subscriberId, 't' => $tenantId]
        );
    }
}
