<?php

declare(strict_types=1);

namespace Xentibill\Http\Controllers;

use Xentibill\Core\Auth;
use Xentibill\Core\Request;
use Xentibill\Core\Response;
use Xentibill\Http\Controller;

final class PackageController extends Controller
{
    public function index(Request $r): Response
    {
        $rows = $this->db()->all(
            "SELECT p.*, (SELECT count(*) FROM service_accounts sa WHERE sa.package_id = p.id AND sa.status = 'active') AS active_users
               FROM packages p WHERE p.tenant_id = :t ORDER BY p.service_type, p.sort, p.price_kes",
            ['t' => $this->tenantId()]
        );
        return $this->view('packages/index', ['rows' => $rows]);
    }

    public function create(Request $r): Response
    {
        return $this->view('packages/form', ['pkg' => ['service_type' => 'hotspot', 'device_limit' => 1, 'active' => true], 'error' => null]);
    }

    public function store(Request $r): Response
    {
        [$data, $error] = $this->validate($r);
        if ($error) {
            return $this->view('packages/form', ['pkg' => $r->post, 'error' => $error], 'layout', 422);
        }
        $id = $this->db()->insert('packages', $data + ['tenant_id' => $this->tenantId()]);
        Auth::audit('package.create', 'package', $id);
        return $this->back('/packages', 'Package created.');
    }

    public function edit(Request $r): Response
    {
        $pkg = $this->owned('packages', (int) $r->param('id'));
        return $pkg ? $this->view('packages/form', ['pkg' => $pkg, 'error' => null]) : $this->notFound();
    }

    public function update(Request $r): Response
    {
        $pkg = $this->owned('packages', (int) $r->param('id'));
        if ($pkg === null) {
            return $this->notFound();
        }
        [$data, $error] = $this->validate($r);
        if ($error) {
            return $this->view('packages/form', ['pkg' => $r->post + ['id' => $pkg['id']], 'error' => $error], 'layout', 422);
        }
        unset($data['service_type']); // type can't change once accounts use it
        $this->db()->update('packages', $data, ['id' => $pkg['id']]);
        Auth::audit('package.update', 'package', (int) $pkg['id']);
        return $this->back('/packages', 'Package saved. Speed changes apply when users next connect.');
    }

    /** @return array{0:array<string,mixed>,1:?string} */
    private function validate(Request $r): array
    {
        $unit = $r->str('validity_unit', 'days');
        $mult = ['minutes' => 1, 'hours' => 60, 'days' => 1440, 'months' => 43200][$unit] ?? 1440;
        $nullable = static fn (int $v): ?int => $v > 0 ? $v : null;
        $data = [
            'name' => $r->str('name'),
            'service_type' => $r->str('service_type') === 'pppoe' ? 'pppoe' : 'hotspot',
            'price_kes' => $r->int('price_kes'),
            'validity_minutes' => $r->int('validity') * $mult,
            'rate_up_kbps' => (int) round((float) $r->str('rate_up_mbps') * 1024),
            'rate_down_kbps' => (int) round((float) $r->str('rate_down_mbps') * 1024),
            'data_cap_mb' => $nullable((int) round((float) $r->str('data_cap_gb') * 1024)),
            'fup_up_kbps' => $nullable((int) round((float) $r->str('fup_up_mbps') * 1024)),
            'fup_down_kbps' => $nullable((int) round((float) $r->str('fup_down_mbps') * 1024)),
            'device_limit' => max(1, $r->int('device_limit', 1)),
            'ip_pool' => preg_match('/^[\w.-]{1,32}$/', $r->str('ip_pool')) ? $r->str('ip_pool') : null,
            'active' => $r->str('active') === '1',
            'sort' => $r->int('sort'),
        ];
        $error = match (true) {
            $data['name'] === '' => 'Name is required',
            $data['price_kes'] < 0 => 'Price cannot be negative',
            $data['validity_minutes'] < 1 => 'Validity is required',
            $data['rate_up_kbps'] < 1 || $data['rate_down_kbps'] < 1 => 'Upload and download speeds are required',
            ($data['fup_up_kbps'] === null) !== ($data['fup_down_kbps'] === null) => 'Set both FUP speeds or neither',
            default => null,
        };
        return [$data, $error];
    }
}
