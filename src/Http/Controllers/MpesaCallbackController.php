<?php

declare(strict_types=1);

namespace Xentibill\Http\Controllers;

use Throwable;
use Xentibill\Core\Db;
use Xentibill\Core\Request;
use Xentibill\Core\Response;
use Xentibill\Http\Controller;
use Xentibill\Services\Billing\SubscriberService;
use Xentibill\Services\Payments\PaymentService;
use Xentibill\Services\TenantSettings;

/**
 * Safaricom webhooks. These must answer quickly: they only record and queue.
 * The per-tenant secret token in the URL authenticates the caller; additionally restrict
 * /callbacks/ to Safaricom's IP ranges at the reverse proxy in production.
 */
final class MpesaCallbackController extends Controller
{
    private function tenant(Request $r): ?int
    {
        $tenantId = (int) $r->param('tenant');
        if ($tenantId <= 0 || !Db::get()->value("SELECT 1 FROM tenants WHERE id = :id AND status = 'active'", ['id' => $tenantId])) {
            return null;
        }
        return hash_equals(TenantSettings::callbackToken($tenantId), $r->param('token')) ? $tenantId : null;
    }

    private function log(string $kind, string $body): void
    {
        $dir = XB_ROOT . '/storage/logs';
        if (is_dir($dir) || @mkdir($dir, 0775, true)) {
            @file_put_contents($dir . '/mpesa.log', sprintf("[%s] %s %s\n", date('c'), $kind, $body), FILE_APPEND);
        }
    }

    public function stk(Request $r): Response
    {
        $this->log('stk', $r->body());
        $tenant = $this->tenant($r);
        if ($tenant === null) {
            return Response::json(['ResultCode' => 1, 'ResultDesc' => 'Rejected'], 403);
        }
        try {
            (new PaymentService())->handleStkCallback($tenant, $r->json());
        } catch (Throwable $e) {
            error_log('[xentibill] STK callback error: ' . $e->getMessage());
        }
        return Response::json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    public function validation(Request $r): Response
    {
        $tenant = $this->tenant($r);
        if ($tenant === null) {
            return Response::json(['ResultCode' => 'C2B00012', 'ResultDesc' => 'Rejected'], 403);
        }
        $settings = TenantSettings::get($tenant);
        if (!empty($settings['c2b_validate_accounts'])) {
            $body = $r->json();
            $sub = (new SubscriberService())->matchForPayment($tenant, (string) ($body['BillRefNumber'] ?? ''), null);
            if ($sub === null) {
                return Response::json(['ResultCode' => 'C2B00012', 'ResultDesc' => 'Invalid Account Number']);
            }
        }
        return Response::json(['ResultCode' => '0', 'ResultDesc' => 'Accepted']);
    }

    public function confirmation(Request $r): Response
    {
        $this->log('c2b', $r->body());
        $tenant = $this->tenant($r);
        if ($tenant === null) {
            return Response::json(['ResultCode' => 1, 'ResultDesc' => 'Rejected'], 403);
        }
        try {
            (new PaymentService())->handleC2bConfirmation($tenant, $r->json());
        } catch (Throwable $e) {
            error_log('[xentibill] C2B confirmation error: ' . $e->getMessage());
        }
        return Response::json(['ResultCode' => 0, 'ResultDesc' => 'Success']);
    }
}
