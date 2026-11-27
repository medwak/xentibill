<?php

declare(strict_types=1);

namespace Xentibill\Http\Controllers;

use InvalidArgumentException;
use RuntimeException;
use Xentibill\Core\Auth;
use Xentibill\Core\Request;
use Xentibill\Core\Response;
use Xentibill\Http\Controller;
use Xentibill\Jobs\Queue;
use Xentibill\Services\Billing\AccountService;
use Xentibill\Services\Billing\SubscriberService;
use Xentibill\Services\Payments\Daraja;
use Xentibill\Services\Payments\PaymentService;
use Xentibill\Services\TenantSettings;

final class SubscriberController extends Controller
{
    public function index(Request $r): Response
    {
        $q = $r->str('q');
        $status = $r->str('status');
        $where = ['s.tenant_id = :t'];
        $params = ['t' => $this->tenantId()];
        if ($q !== '') {
            $where[] = '(s.name ILIKE :q OR s.account_no ILIKE :q OR s.phone ILIKE :q OR EXISTS (
                SELECT 1 FROM service_accounts x WHERE x.subscriber_id = s.id AND x.username ILIKE :q))';
            $params['q'] = '%' . $q . '%';
        }
        if (in_array($status, ['active', 'expired', 'suspended'], true)) {
            $where[] = 'EXISTS (SELECT 1 FROM service_accounts x WHERE x.subscriber_id = s.id AND x.status = :st)';
            $params['st'] = $status;
        }
        $page = max(1, $r->int('page', 1));
        $params['off'] = ($page - 1) * 50;
        $rows = $this->db()->all(
            'SELECT s.*, COALESCE(w.balance_kes, 0) AS balance,
                    (SELECT string_agg(sa.username || \':\' || sa.status, \',\' ORDER BY sa.id) FROM service_accounts sa WHERE sa.subscriber_id = s.id) AS accounts,
                    (SELECT min(sa.expires_at) FROM service_accounts sa WHERE sa.subscriber_id = s.id AND sa.status = \'active\') AS next_expiry
               FROM subscribers s LEFT JOIN wallets w ON w.subscriber_id = s.id
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY s.id DESC LIMIT 51 OFFSET :off',
            $params
        );
        $hasMore = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        return $this->view('subscribers/index', compact('rows', 'q', 'status', 'page', 'hasMore'));
    }

    public function create(Request $r): Response
    {
        return $this->view('subscribers/create', ['old' => [], 'error' => null, 'packages' => $this->packages(), 'routers' => $this->routers()]);
    }

    public function store(Request $r): Response
    {
        try {
            $id = $this->db()->transaction(function () use ($r) {
                $id = (new SubscriberService())->create($this->tenantId(), [
                    'name' => $r->str('name'),
                    'phone' => $r->str('phone'),
                    'email' => $r->str('email'),
                    'location' => $r->str('location'),
                    'account_no' => $r->str('account_no'),
                ]);
                if ($r->int('package_id') > 0) {
                    (new AccountService())->create($this->tenantId(), [
                        'subscriber_id' => $id,
                        'package_id' => $r->int('package_id'),
                        'username' => $r->str('username'),
                        'password' => $r->str('password'),
                        'router_id' => $r->int('router_id') ?: null,
                        'mac' => $r->str('mac'),
                        'static_ip' => $r->str('static_ip'),
                    ]);
                }
                return $id;
            });
        } catch (InvalidArgumentException $e) {
            return $this->view('subscribers/create', ['old' => $r->post, 'error' => $e->getMessage(), 'packages' => $this->packages(), 'routers' => $this->routers()], 'layout', 422);
        }
        Auth::audit('subscriber.create', 'subscriber', $id);
        return $this->back("/subscribers/$id", 'Subscriber created. Record a payment to activate the account.');
    }

    public function show(Request $r): Response
    {
        $sub = $this->owned('subscribers', (int) $r->param('id'));
        if ($sub === null) {
            return $this->notFound();
        }
        $db = $this->db();
        $p = ['s' => $sub['id']];
        $accounts = $db->all(
            "SELECT sa.*, pk.name AS package_name, pk.price_kes, pk.rate_down_kbps, ro.name AS router_name,
                    (SELECT count(*) FROM radacct a JOIN routers x ON x.vpn_ip = a.nasipaddress AND x.tenant_id = sa.tenant_id
                      WHERE a.username = sa.username AND a.acctstoptime IS NULL) AS online
               FROM service_accounts sa JOIN packages pk ON pk.id = sa.package_id LEFT JOIN routers ro ON ro.id = sa.router_id
              WHERE sa.subscriber_id = :s ORDER BY sa.id",
            $p
        );
        $balance = (int) $db->value('SELECT balance_kes FROM wallets WHERE subscriber_id = :s', $p);
        $ledger = $db->all('SELECT * FROM wallet_ledger WHERE subscriber_id = :s ORDER BY id DESC LIMIT 20', $p);
        $payments = $db->all('SELECT * FROM payments WHERE subscriber_id = :s ORDER BY id DESC LIMIT 20', $p);
        $usage = $db->all(
            "SELECT a.username, a.acctstarttime, a.acctstoptime, a.acctsessiontime, a.acctinputoctets, a.acctoutputoctets,
                    host(a.framedipaddress) AS ip, a.callingstationid
               FROM radacct a JOIN routers x ON x.vpn_ip = a.nasipaddress AND x.tenant_id = :t
              WHERE a.username IN (SELECT username FROM service_accounts WHERE subscriber_id = :s)
              ORDER BY a.radacctid DESC LIMIT 15",
            ['s' => $sub['id'], 't' => $this->tenantId()]
        );
        return $this->view('subscribers/show', [
            'sub' => $sub,
            'accounts' => $accounts,
            'balance' => $balance,
            'ledger' => $ledger,
            'payments' => $payments,
            'usage' => $usage,
            'packages' => $this->packages(),
            'routers' => $this->routers(),
        ]);
    }

    public function update(Request $r): Response
    {
        $sub = $this->owned('subscribers', (int) $r->param('id'));
        if ($sub === null) {
            return $this->notFound();
        }
        $phone = $r->str('phone') === '' ? null : normalize_phone($r->str('phone'));
        if ($r->str('phone') !== '' && $phone === null) {
            return $this->back("/subscribers/{$sub['id']}", 'Invalid phone number', 'error');
        }
        $this->db()->update('subscribers', [
            'name' => $r->str('name') ?: $sub['name'],
            'phone' => $phone,
            'email' => $r->str('email') ?: null,
            'location' => $r->str('location') ?: null,
        ], ['id' => $sub['id']]);
        return $this->back("/subscribers/{$sub['id']}", 'Saved.');
    }

    public function addAccount(Request $r): Response
    {
        $id = (int) $r->param('id');
        try {
            (new AccountService())->create($this->tenantId(), [
                'subscriber_id' => $id,
                'package_id' => $r->int('package_id'),
                'username' => $r->str('username'),
                'password' => $r->str('password'),
                'router_id' => $r->int('router_id') ?: null,
                'mac' => $r->str('mac'),
                'static_ip' => $r->str('static_ip'),
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->back("/subscribers/$id", $e->getMessage(), 'error');
        }
        return $this->back("/subscribers/$id", 'Account added.');
    }

    public function cashPayment(Request $r): Response
    {
        $id = (int) $r->param('id');
        try {
            (new PaymentService())->recordManual($this->tenantId(), $id, $r->int('amount'), Auth::id(), $r->str('reference'));
        } catch (InvalidArgumentException $e) {
            return $this->back("/subscribers/$id", $e->getMessage(), 'error');
        }
        Auth::audit('payment.manual', 'subscriber', $id, ['amount' => $r->int('amount')]);
        return $this->back("/subscribers/$id", 'Payment recorded and applied.');
    }

    /** Send an M-Pesa prompt to the subscriber's phone for one account's package price. */
    public function stkPrompt(Request $r): Response
    {
        $sub = $this->owned('subscribers', (int) $r->param('id'));
        if ($sub === null) {
            return $this->notFound();
        }
        $acc = $this->db()->one(
            'SELECT sa.*, p.price_kes, p.name AS package_name FROM service_accounts sa JOIN packages p ON p.id = sa.package_id
              WHERE sa.id = :id AND sa.subscriber_id = :s',
            ['id' => $r->int('account_id'), 's' => $sub['id']]
        );
        $phone = normalize_phone($r->str('phone') ?: (string) $sub['phone']);
        if ($acc === null || $phone === null) {
            return $this->back("/subscribers/{$sub['id']}", 'Choose an account and make sure the phone number is valid.', 'error');
        }
        try {
            $tenant = $this->tenantId();
            $checkout = (new Daraja(TenantSettings::get($tenant)))->stkPush(
                $phone,
                (int) $acc['price_kes'],
                (string) $sub['account_no'],
                'Internet',
                url("/callbacks/mpesa/stk/$tenant/" . TenantSettings::callbackToken($tenant))
            );
            (new PaymentService())->recordStkRequest($tenant, $checkout, $phone, (int) $acc['price_kes'], (string) $sub['account_no'], (int) $sub['id'], (int) $acc['id']);
        } catch (RuntimeException $e) {
            return $this->back("/subscribers/{$sub['id']}", $e->getMessage(), 'error');
        }
        return $this->back("/subscribers/{$sub['id']}", "M-Pesa prompt sent to $phone.");
    }

    public function accountAction(Request $r): Response
    {
        $tenant = $this->tenantId();
        $svc = new AccountService();
        try {
            $acc = $svc->find($tenant, (int) $r->param('id'));
        } catch (InvalidArgumentException) {
            return $this->notFound();
        }
        $back = '/subscribers/' . $acc['subscriber_id'];
        $action = $r->str('action');
        try {
            switch ($action) {
                case 'suspend':
                    $svc->suspend($tenant, (int) $acc['id']);
                    $msg = 'Account suspended and disconnected.';
                    break;
                case 'unsuspend':
                    $svc->unsuspend($tenant, (int) $acc['id']);
                    $msg = 'Account restored.';
                    break;
                case 'extend':
                    $days = max(1, min(365, $r->int('days', 1)));
                    $svc->extend($tenant, (int) $acc['id'], $days * 1440);
                    $msg = "Extended by $days day(s) at no charge.";
                    break;
                case 'renew':
                    $msg = $svc->renew((int) $acc['id']) ? 'Renewed from wallet.' : 'Wallet balance is too low to renew.';
                    break;
                case 'package':
                    $svc->changePackage($tenant, (int) $acc['id'], $r->int('package_id'));
                    $msg = 'Package changed. The user was disconnected to pick up the new speed.';
                    break;
                case 'disconnect':
                    Queue::push('disconnect', ['tenant_id' => $tenant, 'username' => $acc['username']]);
                    $msg = 'Disconnect sent.';
                    break;
                case 'password':
                    $pw = $r->str('password') ?: random_code(8, 'abcdefghjkmnpqrstuvwxyz23456789');
                    $this->db()->exec('UPDATE service_accounts SET password = :p WHERE id = :id', ['p' => $pw, 'id' => $acc['id']]);
                    $msg = "Password set to $pw.";
                    break;
                case 'autorenew':
                    $this->db()->exec('UPDATE service_accounts SET auto_renew = NOT auto_renew WHERE id = :id', ['id' => $acc['id']]);
                    $msg = 'Auto-renew toggled.';
                    break;
                default:
                    return $this->back($back, 'Unknown action', 'error');
            }
        } catch (InvalidArgumentException $e) {
            return $this->back($back, $e->getMessage(), 'error');
        }
        Auth::audit('account.' . $action, 'service_account', (int) $acc['id']);
        return $this->back($back, $msg);
    }

    /** @return list<array<string,mixed>> */
    private function packages(): array
    {
        return $this->db()->all('SELECT * FROM packages WHERE tenant_id = :t AND active ORDER BY service_type, sort, price_kes', ['t' => $this->tenantId()]);
    }

    /** @return list<array<string,mixed>> */
    private function routers(): array
    {
        return $this->db()->all('SELECT id, name FROM routers WHERE tenant_id = :t ORDER BY name', ['t' => $this->tenantId()]);
    }
}
