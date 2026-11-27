<?php

declare(strict_types=1);

namespace Xentibill\Jobs;

use Throwable;
use Xentibill\Core\Crypto;
use Xentibill\Core\Db;
use Xentibill\Services\Billing\AccountService;
use Xentibill\Services\Network\RouterOsApi;
use Xentibill\Services\Network\WireGuard;
use Xentibill\Services\Payments\Daraja;
use Xentibill\Services\Payments\PaymentService;
use Xentibill\Services\Sms\SmsService;
use Xentibill\Services\TenantSettings;

/** Periodic work. Run `php bin/xentibill schedule` from cron every minute. */
final class Tasks
{
    /** name => interval in seconds */
    public const SCHEDULE = [
        'expiry' => 60,
        'fup' => 300,
        'reminders' => 3600,
        'reconcile' => 900,
        'stale_stk' => 120,
        'router_health' => 120,
        'wireguard' => 300,
        'cleanup' => 86400,
    ];

    private Db $db;

    public function __construct(?Db $db = null)
    {
        $this->db = $db ?? Db::get();
    }

    /** @return list<string> tasks that ran */
    public function runDue(): array
    {
        $ran = [];
        foreach (self::SCHEDULE as $name => $interval) {
            $due = $this->db->value(
                "INSERT INTO schedule_runs (name, last_run_at) VALUES (:n, now())
                 ON CONFLICT (name) DO UPDATE SET last_run_at = now()
                   WHERE schedule_runs.last_run_at <= now() - make_interval(secs => :i) + interval '5 seconds'
                 RETURNING name",
                ['n' => $name, 'i' => $interval]
            );
            if ($due === null) {
                continue;
            }
            try {
                $this->run($name);
                $ran[] = $name;
            } catch (Throwable $e) {
                fwrite(STDERR, sprintf("[%s] task %s failed: %s\n", date('c'), $name, $e->getMessage()));
            }
        }
        return $ran;
    }

    public function run(string $name): mixed
    {
        return match ($name) {
            'expiry' => $this->expiry(),
            'fup' => $this->fup(),
            'reminders' => $this->reminders(),
            'reconcile' => $this->reconcile(),
            'stale_stk' => $this->staleStk(),
            'router_health' => $this->routerHealth(),
            'wireguard' => WireGuard::writeHubPeers(),
            'cleanup' => $this->cleanup(),
            default => throw new \InvalidArgumentException("Unknown task $name"),
        };
    }

    /**
     * Accounts past their expiry: auto-renew from the wallet if it covers the package,
     * otherwise mark expired, kick the session and tell the customer.
     * @return array{renewed:int,expired:int}
     */
    public function expiry(): array
    {
        $accounts = new AccountService($this->db);
        $sms = new SmsService($this->db);
        $renewed = 0;
        $expired = 0;
        $due = $this->db->all(
            "SELECT sa.id, sa.tenant_id, sa.username, sa.auto_renew, s.phone, p.name AS package_name, p.price_kes, s.account_no
               FROM service_accounts sa
               JOIN subscribers s ON s.id = sa.subscriber_id
               JOIN packages p ON p.id = sa.package_id
              WHERE sa.status = 'active' AND sa.expires_at <= now()
              LIMIT 500"
        );
        foreach ($due as $a) {
            if ($a['auto_renew'] && $accounts->renew((int) $a['id'])) {
                $renewed++;
                continue;
            }
            $n = $this->db->exec(
                "UPDATE service_accounts SET status = 'expired' WHERE id = :id AND status = 'active' AND expires_at <= now()",
                ['id' => $a['id']]
            );
            if ($n === 0) {
                continue;
            }
            $expired++;
            Queue::push('disconnect', ['tenant_id' => (int) $a['tenant_id'], 'username' => $a['username']]);
            if ($a['phone']) {
                $sms->queue((int) $a['tenant_id'], (string) $a['phone'], sprintf(
                    'Your %s internet plan has expired. Pay %s to account %s to reconnect.',
                    $a['package_name'],
                    kes($a['price_kes']),
                    $a['account_no']
                ));
            }
        }
        $this->db->exec("UPDATE vouchers SET status = 'expired' WHERE status = 'active' AND expires_at <= now()");
        return ['renewed' => $renewed, 'expired' => $expired];
    }

    /** Fair-usage policy: accounts over their data cap this period drop to the FUP speed. */
    public function fup(): int
    {
        $over = $this->db->all(
            "SELECT sa.id, sa.tenant_id, sa.username
               FROM service_accounts sa
               JOIN packages p ON p.id = sa.package_id
              WHERE sa.status = 'active' AND NOT sa.fup_active
                AND p.data_cap_mb IS NOT NULL AND p.fup_up_kbps IS NOT NULL
                AND (SELECT COALESCE(SUM(COALESCE(a.acctinputoctets,0) + COALESCE(a.acctoutputoctets,0)), 0)
                       FROM radacct a JOIN routers r ON r.vpn_ip = a.nasipaddress AND r.tenant_id = sa.tenant_id
                      WHERE a.username = sa.username
                        AND a.acctstarttime >= COALESCE(sa.period_started_at, sa.created_at)) > p.data_cap_mb::bigint * 1048576"
        );
        foreach ($over as $a) {
            $this->db->exec('UPDATE service_accounts SET fup_active = true WHERE id = :id', ['id' => $a['id']]);
            Queue::push('disconnect', ['tenant_id' => (int) $a['tenant_id'], 'username' => $a['username']]);
        }
        return count($over);
    }

    /** SMS reminders at 3 days, 1 day and 2 hours before expiry (each sent once per period). */
    public function reminders(): int
    {
        $sent = 0;
        $sms = new SmsService($this->db);
        $windows = ['3d' => '3 days', '1d' => '1 day', '2h' => '2 hours'];
        foreach ($windows as $tag => $interval) {
            $rows = $this->db->all(
                "SELECT sa.id, sa.tenant_id, sa.expires_at, s.phone, s.account_no, p.name AS package_name, p.price_kes,
                        COALESCE(w.balance_kes, 0) AS balance
                   FROM service_accounts sa
                   JOIN subscribers s ON s.id = sa.subscriber_id
                   JOIN packages p ON p.id = sa.package_id
                   LEFT JOIN wallets w ON w.subscriber_id = s.id
                  WHERE sa.status = 'active' AND s.phone IS NOT NULL
                    AND sa.expires_at > now() AND sa.expires_at <= now() + CAST(:iv AS interval)
                    AND NOT jsonb_exists(sa.reminders_sent, :tag)",
                ['iv' => $interval, 'tag' => $tag]
            );
            foreach ($rows as $r) {
                $this->db->exec(
                    'UPDATE service_accounts SET reminders_sent = reminders_sent || to_jsonb(CAST(:tag AS text)) WHERE id = :id',
                    ['tag' => $tag, 'id' => $r['id']]
                );
                if ((int) $r['balance'] >= (int) $r['price_kes']) {
                    continue; // will auto-renew from wallet
                }
                $sms->queue((int) $r['tenant_id'], (string) $r['phone'], sprintf(
                    'Reminder: your %s plan expires %s. Pay %s to account %s to stay connected.',
                    $r['package_name'],
                    fmt_dt((string) $r['expires_at']),
                    kes($r['price_kes']),
                    $r['account_no']
                ));
                $sent++;
            }
        }
        return $sent;
    }

    /** Retry matching unmatched payments (e.g. the subscriber was created after paying). */
    public function reconcile(): int
    {
        $matched = 0;
        $service = new PaymentService($this->db);
        $subs = new \Xentibill\Services\Billing\SubscriberService($this->db);
        foreach ($this->db->all("SELECT * FROM payments WHERE status = 'unmatched' AND created_at > now() - interval '30 days'") as $p) {
            $sub = $subs->matchForPayment((int) $p['tenant_id'], $p['account_ref'], $p['phone']);
            if ($sub) {
                $service->assign((int) $p['tenant_id'], (int) $p['id'], (int) $sub['id']);
                $matched++;
            }
        }
        return $matched;
    }

    /** STK pushes with no callback: ask Daraja, then give up after 15 minutes. */
    public function staleStk(): int
    {
        $n = 0;
        $rows = $this->db->all(
            "SELECT * FROM payments WHERE provider = 'mpesa_stk' AND status = 'pending'
              AND created_at < now() - interval '90 seconds' ORDER BY id LIMIT 100"
        );
        foreach ($rows as $p) {
            $age = time() - strtotime((string) $p['created_at']);
            try {
                $q = (new Daraja(TenantSettings::get((int) $p['tenant_id'])))->stkQuery((string) $p['checkout_request_id']);
                $code = $q['ResultCode'] ?? null;
                if ($code !== null && (string) $code !== '0') {
                    $this->markFailed($p, (string) ($q['ResultDesc'] ?? 'Not completed'));
                    $n++;
                    continue;
                }
                // ResultCode 0 means paid: the callback carries the receipt, so keep waiting for it.
            } catch (Throwable) {
                // ignore and fall through to the timeout
            }
            if ($age > 900) {
                $this->markFailed($p, 'Timed out waiting for M-Pesa');
                $n++;
            }
        }
        return $n;
    }

    /** @param array<string,mixed> $p */
    private function markFailed(array $p, string $reason): void
    {
        $this->db->exec("UPDATE payments SET status = 'failed', failure_reason = :r WHERE id = :id AND status = 'pending'", ['r' => $reason, 'id' => $p['id']]);
        if ($p['hotspot_purchase_id']) {
            $this->db->exec("UPDATE hotspot_purchases SET status = 'failed' WHERE id = :id AND status = 'pending'", ['id' => $p['hotspot_purchase_id']]);
        }
    }

    /** Poll each router's /system/resource over the VPN. */
    public function routerHealth(): int
    {
        $online = 0;
        foreach ($this->db->all('SELECT id, host(vpn_ip) AS ip, api_user, api_pass_enc, last_seen_at FROM routers') as $r) {
            $api = new RouterOsApi();
            try {
                $api->connect((string) $r['ip'], (string) $r['api_user'], (string) Crypto::decrypt((string) $r['api_pass_enc']), 8728, 3);
                $res = $api->command('/system/resource/print')[0] ?? [];
                $active = count($api->command('/ppp/active/print', ['.proplist' => '.id'])) + count($api->command('/ip/hotspot/active/print', ['.proplist' => '.id']));
                $health = [
                    'uptime' => $res['uptime'] ?? null,
                    'cpu_load' => isset($res['cpu-load']) ? (int) $res['cpu-load'] : null,
                    'free_memory' => isset($res['free-memory']) ? (int) $res['free-memory'] : null,
                    'total_memory' => isset($res['total-memory']) ? (int) $res['total-memory'] : null,
                    'version' => $res['version'] ?? null,
                    'board' => $res['board-name'] ?? null,
                    'active_sessions' => $active,
                    'checked_at' => date('c'),
                ];
                $this->db->exec(
                    "UPDATE routers SET status = 'online', last_seen_at = now(), health = :h WHERE id = :id",
                    ['h' => json_encode($health), 'id' => $r['id']]
                );
                $online++;
            } catch (Throwable) {
                // Still online if RADIUS accounting heard from it recently.
                $this->db->exec(
                    "UPDATE routers SET status = CASE WHEN last_seen_at > now() - interval '10 minutes' THEN 'online'
                                                      WHEN last_seen_at IS NULL THEN 'pending' ELSE 'offline' END
                      WHERE id = :id",
                    ['id' => $r['id']]
                );
            } finally {
                $api->close();
            }
        }
        return $online;
    }

    public function cleanup(): int
    {
        $n = $this->db->exec("DELETE FROM jobs WHERE failed_at < now() - interval '30 days'");
        $n += $this->db->exec("DELETE FROM radpostauth WHERE authdate < now() - interval '90 days'");
        $n += $this->db->exec("UPDATE hotspot_purchases SET status = 'failed' WHERE status = 'pending' AND created_at < now() - interval '1 day'");
        return $n;
    }
}
