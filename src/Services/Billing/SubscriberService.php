<?php

declare(strict_types=1);

namespace Xentibill\Services\Billing;

use InvalidArgumentException;
use Xentibill\Core\Db;

final class SubscriberService
{
    private Db $db;

    public function __construct(?Db $db = null)
    {
        $this->db = $db ?? Db::get();
    }

    /** @param array{name:string,phone?:?string,email?:?string,location?:?string,account_no?:?string} $data */
    public function create(int $tenantId, array $data): int
    {
        $name = trim($data['name']);
        if ($name === '') {
            throw new InvalidArgumentException('Name is required');
        }
        $phone = null;
        if (!empty($data['phone'])) {
            $phone = normalize_phone($data['phone']);
            if ($phone === null) {
                throw new InvalidArgumentException('Enter a valid Kenyan phone number, e.g. 0712345678');
            }
        }
        $accountNo = strtoupper(trim((string) ($data['account_no'] ?? ''))) ?: $this->nextAccountNo($tenantId);
        if (!preg_match('/^[A-Z0-9-]{2,20}$/', $accountNo)) {
            throw new InvalidArgumentException('Account number may only contain letters, digits and dashes');
        }
        if ($this->db->value('SELECT 1 FROM subscribers WHERE tenant_id = :t AND account_no = :a', ['t' => $tenantId, 'a' => $accountNo])) {
            throw new InvalidArgumentException("Account number $accountNo already exists");
        }
        return $this->db->transaction(function (Db $db) use ($tenantId, $name, $phone, $accountNo, $data) {
            $id = $db->insert('subscribers', [
                'tenant_id' => $tenantId,
                'account_no' => $accountNo,
                'name' => $name,
                'phone' => $phone,
                'email' => ($data['email'] ?? '') ?: null,
                'location' => ($data['location'] ?? '') ?: null,
            ]);
            $db->exec('INSERT INTO wallets (subscriber_id, tenant_id) VALUES (:s, :t)', ['s' => $id, 't' => $tenantId]);
            return $id;
        });
    }

    /** Short, M-Pesa friendly account numbers: XB1001, XB1002, ... */
    public function nextAccountNo(int $tenantId): string
    {
        $max = (int) $this->db->value(
            "SELECT COALESCE(MAX(NULLIF(regexp_replace(account_no, '\\D', '', 'g'), '')::bigint), 1000)
               FROM subscribers WHERE tenant_id = :t AND account_no ~ '^XB[0-9]+$'",
            ['t' => $tenantId]
        );
        return 'XB' . ($max + 1);
    }

    /** Find a subscriber for an incoming payment: account number first, then phone. */
    public function matchForPayment(int $tenantId, ?string $accountRef, ?string $phone): ?array
    {
        $ref = strtoupper(trim((string) $accountRef));
        if ($ref !== '') {
            $sub = $this->db->one('SELECT * FROM subscribers WHERE tenant_id = :t AND upper(account_no) = :a', ['t' => $tenantId, 'a' => $ref]);
            if ($sub) {
                return $sub;
            }
            // Customers often type their PPPoE username as the account number.
            $sub = $this->db->one(
                'SELECT s.* FROM subscribers s JOIN service_accounts sa ON sa.subscriber_id = s.id
                  WHERE s.tenant_id = :t AND upper(sa.username) = :a LIMIT 1',
                ['t' => $tenantId, 'a' => $ref]
            );
            if ($sub) {
                return $sub;
            }
        }
        $norm = normalize_phone($phone);
        if ($norm !== null) {
            $matches = $this->db->all('SELECT * FROM subscribers WHERE tenant_id = :t AND phone = :p LIMIT 2', ['t' => $tenantId, 'p' => $norm]);
            if (count($matches) === 1) {
                return $matches[0];
            }
        }
        return null;
    }
}
