<?php

declare(strict_types=1);

namespace Xentibill\Http\Controllers;

use InvalidArgumentException;
use Xentibill\Core\Auth;
use Xentibill\Core\Request;
use Xentibill\Core\Response;
use Xentibill\Http\Controller;
use Xentibill\Services\Hotspot\VoucherService;

final class VoucherController extends Controller
{
    public function index(Request $r): Response
    {
        $t = ['t' => $this->tenantId()];
        $batches = $this->db()->all(
            "SELECT b.*, p.name AS package_name, p.price_kes,
                    count(v.*) FILTER (WHERE v.status = 'unused') AS unused,
                    count(v.*) FILTER (WHERE v.status = 'active') AS active,
                    count(v.*) FILTER (WHERE v.status = 'expired') AS expired
               FROM voucher_batches b JOIN packages p ON p.id = b.package_id LEFT JOIN vouchers v ON v.batch_id = b.id
              WHERE b.tenant_id = :t GROUP BY b.id, p.name, p.price_kes ORDER BY b.id DESC LIMIT 100",
            $t
        );
        $packages = $this->db()->all("SELECT * FROM packages WHERE tenant_id = :t AND service_type = 'hotspot' AND active ORDER BY sort, price_kes", $t);
        $lookup = null;
        if ($r->str('code') !== '') {
            $lookup = $this->db()->one(
                'SELECT v.*, p.name AS package_name FROM vouchers v JOIN packages p ON p.id = v.package_id WHERE v.tenant_id = :t AND v.code = :c',
                $t + ['c' => strtoupper($r->str('code'))]
            ) ?: false;
        }
        return $this->view('vouchers/index', compact('batches', 'packages', 'lookup'));
    }

    public function generate(Request $r): Response
    {
        try {
            $id = (new VoucherService())->generate(
                $this->tenantId(),
                $r->int('package_id'),
                $r->int('quantity'),
                $r->str('prefix'),
                $r->int('length', 6),
                Auth::id(),
                $r->str('note') ?: null
            );
        } catch (InvalidArgumentException $e) {
            return $this->back('/vouchers', $e->getMessage(), 'error');
        }
        Auth::audit('vouchers.generate', 'voucher_batch', $id, ['quantity' => $r->int('quantity')]);
        return $this->back('/vouchers', 'Vouchers generated.');
    }

    public function print(Request $r): Response
    {
        $batch = $this->owned('voucher_batches', (int) $r->param('id'));
        if ($batch === null) {
            return $this->notFound();
        }
        $rows = $this->db()->all(
            "SELECT v.code, p.name, p.price_kes, p.validity_minutes FROM vouchers v JOIN packages p ON p.id = v.package_id
              WHERE v.batch_id = :b AND v.status = 'unused' ORDER BY v.id",
            ['b' => $batch['id']]
        );
        return $this->view('vouchers/print', ['rows' => $rows, 'tenant' => Auth::user()['tenant_name']], null);
    }

    public function csv(Request $r): Response
    {
        $batch = $this->owned('voucher_batches', (int) $r->param('id'));
        if ($batch === null) {
            return $this->notFound();
        }
        $rows = $this->db()->all(
            'SELECT v.code, p.name AS package, p.price_kes, v.status, v.first_used_at, v.expires_at
               FROM vouchers v JOIN packages p ON p.id = v.package_id WHERE v.batch_id = :b ORDER BY v.id',
            ['b' => $batch['id']]
        );
        $fh = fopen('php://temp', 'w+');
        fputcsv($fh, ['code', 'package', 'price_kes', 'status', 'first_used_at', 'expires_at']);
        foreach ($rows as $row) {
            fputcsv($fh, array_values($row));
        }
        rewind($fh);
        $res = Response::text((string) stream_get_contents($fh), 200, 'text/csv');
        $res->headers['Content-Disposition'] = 'attachment; filename="vouchers-batch-' . $batch['id'] . '.csv"';
        return $res;
    }
}
