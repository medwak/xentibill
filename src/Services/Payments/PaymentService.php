<?php

declare(strict_types=1);

namespace Xentibill\Services\Payments;

use InvalidArgumentException;
use PDOException;
use Xentibill\Core\Db;
use Xentibill\Jobs\Queue;
use Xentibill\Services\Billing\AccountService;
use Xentibill\Services\Billing\SubscriberService;
use Xentibill\Services\Sms\SmsService;

/**
 * One pipeline for every shilling:
 *   callback -> payments row (unique receipt) -> ApplyPayment job -> wallet credit -> renewal -> SMS
 * Callbacks only insert and queue; apply() does the work and is safe to run more than once.
 */
final class PaymentService
{
    private Db $db;

    public function __construct(?Db $db = null)
    {
        $this->db = $db ?? Db::get();
    }

    // ---- Recording -------------------------------------------------------------------------------

    /** Called right after a successful STK push request. */
    public function recordStkRequest(int $tenantId, string $checkoutRequestId, string $phone, int $amount, string $accountRef, ?int $subscriberId = null, ?int $accountId = null, ?int $hotspotPurchaseId = null): int
    {
        return $this->db->insert('payments', [
            'tenant_id' => $tenantId,
            'provider' => 'mpesa_stk',
            'checkout_request_id' => $checkoutRequestId,
            'phone' => $phone,
            'amount_kes' => $amount,
            'account_ref' => $accountRef,
            'subscriber_id' => $subscriberId,
            'service_account_id' => $accountId,
            'hotspot_purchase_id' => $hotspotPurchaseId,
            'status' => 'pending',
        ]);
    }

    /**
     * Daraja STK callback body: {"Body":{"stkCallback":{"CheckoutRequestID":..,"ResultCode":0,"CallbackMetadata":{"Item":[..]}}}}
     * Returns the payment id, or null if the CheckoutRequestID is unknown for this tenant.
     * @param array<string,mixed> $body
     */
    public function handleStkCallback(int $tenantId, array $body): ?int
    {
        $cb = $body['Body']['stkCallback'] ?? null;
        if (!is_array($cb) || empty($cb['CheckoutRequestID'])) {
            throw new InvalidArgumentException('Malformed STK callback');
        }
        $payment = $this->db->one(
            'SELECT * FROM payments WHERE checkout_request_id = :c AND tenant_id = :t',
            ['c' => $cb['CheckoutRequestID'], 't' => $tenantId]
        );
        if ($payment === null) {
            return null;
        }
        if ($payment['status'] !== 'pending') {
            return (int) $payment['id']; // duplicate callback
        }

        if ((int) ($cb['ResultCode'] ?? -1) !== 0) {
            $this->db->exec(
                "UPDATE payments SET status = 'failed', failure_reason = :r, raw = :raw WHERE id = :id",
                ['r' => (string) ($cb['ResultDesc'] ?? 'Failed'), 'raw' => json_encode($body), 'id' => $payment['id']]
            );
            if ($payment['hotspot_purchase_id']) {
                $this->db->exec("UPDATE hotspot_purchases SET status = 'failed' WHERE id = :id AND status = 'pending'", ['id' => $payment['hotspot_purchase_id']]);
            }
            return (int) $payment['id'];
        }

        $meta = [];
        foreach ($cb['CallbackMetadata']['Item'] ?? [] as $item) {
            if (isset($item['Name'])) {
                $meta[$item['Name']] = $item['Value'] ?? null;
            }
        }
        $receipt = (string) ($meta['MpesaReceiptNumber'] ?? '');
        if ($receipt === '') {
            throw new InvalidArgumentException('STK callback without receipt number');
        }
        try {
            $this->db->exec(
                "UPDATE payments
                    SET status = 'confirmed', provider_ref = :r, amount_kes = :a, phone = COALESCE(:p, phone),
                        raw = :raw, confirmed_at = now()
                  WHERE id = :id AND status = 'pending'",
                [
                    'r' => $receipt,
                    'a' => (int) round((float) ($meta['Amount'] ?? $payment['amount_kes'])),
                    'p' => isset($meta['PhoneNumber']) ? (string) $meta['PhoneNumber'] : null,
                    'raw' => json_encode($body),
                    'id' => $payment['id'],
                ]
            );
        } catch (PDOException $e) {
            if ($e->getCode() === '23505') { // receipt already recorded (e.g. also arrived via C2B)
                $this->db->exec("UPDATE payments SET status = 'failed', failure_reason = 'Duplicate receipt' WHERE id = :id", ['id' => $payment['id']]);
                return (int) $payment['id'];
            }
            throw $e;
        }
        Queue::push('apply_payment', ['payment_id' => (int) $payment['id']]);
        return (int) $payment['id'];
    }

    /**
     * Daraja C2B confirmation (Paybill / Till). Returns the payment id, or null if it was a duplicate.
     * @param array<string,mixed> $body
     */
    public function handleC2bConfirmation(int $tenantId, array $body): ?int
    {
        $receipt = (string) ($body['TransID'] ?? '');
        $amount = (int) round((float) ($body['TransAmount'] ?? 0));
        if ($receipt === '' || $amount <= 0) {
            throw new InvalidArgumentException('Malformed C2B confirmation');
        }
        $accountRef = (string) ($body['BillRefNumber'] ?? '');
        $phone = (string) ($body['MSISDN'] ?? '');
        $sub = (new SubscriberService($this->db))->matchForPayment($tenantId, $accountRef, $phone);

        $id = $this->db->value(
            "INSERT INTO payments (tenant_id, provider, provider_ref, phone, amount_kes, account_ref, subscriber_id, status, raw, confirmed_at)
             VALUES (:t, 'mpesa_c2b', :r, :p, :a, :ref, :s, :st, :raw, now())
             ON CONFLICT (provider_ref) WHERE provider_ref IS NOT NULL DO NOTHING
             RETURNING id",
            [
                't' => $tenantId,
                'r' => $receipt,
                'p' => normalize_phone($phone) ?? $phone,
                'a' => $amount,
                'ref' => $accountRef,
                's' => $sub ? (int) $sub['id'] : null,
                'st' => $sub ? 'confirmed' : 'unmatched',
                'raw' => json_encode($body),
            ]
        );
        if ($id === null) {
            return null;
        }
        if ($sub) {
            Queue::push('apply_payment', ['payment_id' => (int) $id]);
        }
        return (int) $id;
    }

    /** Cash or other manual payment entered by staff. Applied immediately. */
    public function recordManual(int $tenantId, int $subscriberId, int $amount, ?int $userId, string $reference = '', string $provider = 'cash'): int
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Amount must be greater than zero');
        }
        $sub = $this->db->one('SELECT id FROM subscribers WHERE id = :id AND tenant_id = :t', ['id' => $subscriberId, 't' => $tenantId]);
        if ($sub === null) {
            throw new InvalidArgumentException('Subscriber not found');
        }
        $id = $this->db->insert('payments', [
            'tenant_id' => $tenantId,
            'provider' => $provider,
            'provider_ref' => $reference !== '' ? $reference : null,
            'amount_kes' => $amount,
            'subscriber_id' => $subscriberId,
            'status' => 'confirmed',
            'confirmed_at' => date('c'),
            'recorded_by' => $userId,
        ]);
        $this->apply($id);
        return $id;
    }

    /** Staff assigns an unmatched M-Pesa payment to a subscriber. */
    public function assign(int $tenantId, int $paymentId, int $subscriberId): void
    {
        $n = $this->db->exec(
            "UPDATE payments SET subscriber_id = :s, status = 'confirmed'
              WHERE id = :id AND tenant_id = :t AND status = 'unmatched'
                AND EXISTS (SELECT 1 FROM subscribers WHERE id = :s AND tenant_id = :t)",
            ['s' => $subscriberId, 'id' => $paymentId, 't' => $tenantId]
        );
        if ($n === 0) {
            throw new InvalidArgumentException('Payment cannot be assigned');
        }
        $this->apply($paymentId);
    }

    // ---- Applying --------------------------------------------------------------------------------

    /**
     * Credit a confirmed payment and renew whatever it pays for. Idempotent: only a payment in
     * status 'confirmed' is applied, and the status flips to 'applied' in the same transaction.
     */
    public function apply(int $paymentId): void
    {
        $outcome = $this->db->transaction(function (Db $db) use ($paymentId) {
            $p = $db->one('SELECT * FROM payments WHERE id = :id FOR UPDATE', ['id' => $paymentId]);
            if ($p === null || $p['status'] !== 'confirmed') {
                return null;
            }

            // Hotspot purchase: the payment buys a time-limited session directly.
            if ($p['hotspot_purchase_id']) {
                $db->exec(
                    "UPDATE hotspot_purchases h
                        SET status = 'paid', payment_id = :pid,
                            expires_at = now() + make_interval(mins => pk.validity_minutes)
                       FROM packages pk
                      WHERE pk.id = h.package_id AND h.id = :h AND h.status = 'pending'",
                    ['pid' => $p['id'], 'h' => $p['hotspot_purchase_id']]
                );
                $db->exec("UPDATE payments SET status = 'applied', applied_at = now() WHERE id = :id", ['id' => $p['id']]);
                return ['type' => 'hotspot', 'payment' => $p];
            }

            if (!$p['subscriber_id']) {
                $db->exec("UPDATE payments SET status = 'unmatched' WHERE id = :id", ['id' => $p['id']]);
                return null;
            }

            $accounts = new AccountService($db);
            $accounts->ensureWallet((int) $p['subscriber_id'], (int) $p['tenant_id']);
            $balance = (int) $db->value('SELECT balance_kes FROM wallets WHERE subscriber_id = :s FOR UPDATE', ['s' => $p['subscriber_id']]);
            $newBalance = $balance + (int) $p['amount_kes'];
            $db->exec('UPDATE wallets SET balance_kes = :b WHERE subscriber_id = :s', ['b' => $newBalance, 's' => $p['subscriber_id']]);
            $db->insert('wallet_ledger', [
                'tenant_id' => $p['tenant_id'],
                'subscriber_id' => $p['subscriber_id'],
                'amount_kes' => (int) $p['amount_kes'],
                'kind' => 'topup',
                'payment_id' => $p['id'],
                'balance_after' => $newBalance,
                'note' => $p['provider'] . ($p['provider_ref'] ? ' ' . $p['provider_ref'] : ''),
            ]);
            $db->exec("UPDATE payments SET status = 'applied', applied_at = now() WHERE id = :id", ['id' => $p['id']]);

            // Renew: the targeted account (STK from the portal), otherwise every auto-renew account
            // that has lapsed or is due within 3 days, soonest first, while the wallet covers it.
            if ($p['service_account_id']) {
                $targets = [(int) $p['service_account_id']];
            } else {
                $targets = array_map('intval', array_column($db->all(
                    "SELECT id FROM service_accounts
                      WHERE subscriber_id = :s AND status <> 'suspended' AND auto_renew
                        AND (expires_at IS NULL OR expires_at < now() + interval '3 days')
                      ORDER BY expires_at NULLS FIRST",
                    ['s' => $p['subscriber_id']]
                ), 'id'));
            }
            $renewed = [];
            foreach ($targets as $accId) {
                if ($accounts->renew($accId, false)) {
                    $renewed[] = $accId;
                }
            }
            return ['type' => 'wallet', 'payment' => $p, 'renewed' => $renewed];
        });

        if ($outcome !== null) {
            $this->notify($outcome);
        }
    }

    /** @param array<string,mixed> $outcome */
    private function notify(array $outcome): void
    {
        $p = $outcome['payment'];
        $sms = new SmsService($this->db);
        if ($outcome['type'] === 'hotspot') {
            $h = $this->db->one(
                'SELECT h.*, pk.name AS package_name FROM hotspot_purchases h JOIN packages pk ON pk.id = h.package_id WHERE h.id = :id',
                ['id' => $p['hotspot_purchase_id']]
            );
            if ($h) {
                $sms->queue((int) $p['tenant_id'], (string) $h['phone'], sprintf(
                    'Payment received: %s. WiFi %s active until %s. Login code: %s',
                    kes($p['amount_kes']),
                    $h['package_name'],
                    fmt_dt((string) $h['expires_at']),
                    $h['username']
                ));
            }
            return;
        }
        $sub = $this->db->one('SELECT s.*, w.balance_kes FROM subscribers s LEFT JOIN wallets w ON w.subscriber_id = s.id WHERE s.id = :id', ['id' => $p['subscriber_id']]);
        if (!$sub || !$sub['phone']) {
            return;
        }
        $lines = [sprintf('Received %s for account %s.', kes($p['amount_kes']), $sub['account_no'])];
        foreach ($outcome['renewed'] as $accId) {
            $a = $this->db->one('SELECT sa.username, sa.expires_at, p.name FROM service_accounts sa JOIN packages p ON p.id = sa.package_id WHERE sa.id = :id', ['id' => $accId]);
            if ($a) {
                $lines[] = sprintf('%s (%s) active until %s.', $a['name'], $a['username'], fmt_dt((string) $a['expires_at']));
            }
        }
        if ((int) $sub['balance_kes'] > 0) {
            $lines[] = 'Balance: ' . kes($sub['balance_kes']) . '.';
        }
        $sms->queue((int) $p['tenant_id'], (string) $sub['phone'], implode(' ', $lines));
    }
}
