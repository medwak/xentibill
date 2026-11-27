<?php

declare(strict_types=1);

namespace Xentibill\Http\Controllers;

use RuntimeException;
use Xentibill\Core\Config;
use Xentibill\Core\Db;
use Xentibill\Core\Request;
use Xentibill\Core\Response;
use Xentibill\Core\Session;
use Xentibill\Http\Controller;
use Xentibill\Services\Payments\Daraja;
use Xentibill\Services\Payments\PaymentService;
use Xentibill\Services\TenantSettings;

/** Public page where a PPPoE customer pays by account number (STK push to their phone). */
final class SelfServiceController extends Controller
{
    private function tenant(Request $r): ?array
    {
        return Db::get()->one("SELECT id, name, slug, phone FROM tenants WHERE slug = :s AND status = 'active'", ['s' => $r->param('slug')]);
    }

    private static function key(int $paymentId): string
    {
        return substr(hash_hmac('sha256', 'pay:' . $paymentId, (string) Config::get('APP_KEY', '')), 0, 24);
    }

    public function show(Request $r): Response
    {
        $tenant = $this->tenant($r);
        return $tenant ? $this->view('portal/pay', ['tenant' => $tenant, 'payment' => null, 'statusUrl' => null], 'portal') : $this->notFound();
    }

    public function pay(Request $r): Response
    {
        $tenant = $this->tenant($r);
        if ($tenant === null) {
            return $this->notFound();
        }
        $tid = (int) $tenant['id'];
        $back = '/pay/' . $tenant['slug'];
        $acc = Db::get()->one(
            "SELECT sa.id, sa.subscriber_id, s.account_no, s.phone, p.price_kes
               FROM subscribers s
               JOIN service_accounts sa ON sa.subscriber_id = s.id
               JOIN packages p ON p.id = sa.package_id
              WHERE s.tenant_id = :t AND (upper(s.account_no) = :a OR upper(sa.username) = :a)
              ORDER BY sa.expires_at NULLS FIRST LIMIT 1",
            ['t' => $tid, 'a' => strtoupper($r->str('account'))]
        );
        if ($acc === null) {
            Session::flash('error', 'We could not find that account number.');
            return Response::redirect($back);
        }
        $phone = normalize_phone($r->str('phone'));
        if ($phone === null) {
            Session::flash('error', 'Enter the M-Pesa number to pay from, e.g. 0712345678.');
            return Response::redirect($back);
        }
        try {
            $checkout = (new Daraja(TenantSettings::get($tid)))->stkPush(
                $phone,
                (int) $acc['price_kes'],
                (string) $acc['account_no'],
                'Internet',
                url("/callbacks/mpesa/stk/$tid/" . TenantSettings::callbackToken($tid))
            );
        } catch (RuntimeException) {
            Session::flash('error', 'M-Pesa is unavailable right now. You can also pay via Paybill using your account number.');
            return Response::redirect($back);
        }
        $pid = (new PaymentService())->recordStkRequest($tid, $checkout, $phone, (int) $acc['price_kes'], (string) $acc['account_no'], (int) $acc['subscriber_id'], (int) $acc['id']);
        return Response::redirect("$back/status/$pid/" . self::key($pid));
    }

    public function status(Request $r): Response
    {
        $tenant = $this->tenant($r);
        $pid = (int) $r->param('payment');
        if ($tenant === null || !hash_equals(self::key($pid), $r->param('key'))) {
            return $this->notFound();
        }
        $payment = Db::get()->one(
            'SELECT p.status, p.amount_kes, p.failure_reason, sa.expires_at, sa.username
               FROM payments p LEFT JOIN service_accounts sa ON sa.id = p.service_account_id
              WHERE p.id = :id AND p.tenant_id = :t',
            ['id' => $pid, 't' => $tenant['id']]
        );
        if ($payment === null) {
            return $this->notFound();
        }
        if ($r->wantsJson()) {
            return Response::json(['status' => $payment['status']]);
        }
        return $this->view('portal/pay', ['tenant' => $tenant, 'payment' => $payment, 'statusUrl' => $r->path], 'portal');
    }
}
