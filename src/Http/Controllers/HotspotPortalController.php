<?php

declare(strict_types=1);

namespace Xentibill\Http\Controllers;

use InvalidArgumentException;
use RuntimeException;
use Xentibill\Core\Config;
use Xentibill\Core\Db;
use Xentibill\Core\Request;
use Xentibill\Core\Response;
use Xentibill\Core\Session;
use Xentibill\Http\Controller;
use Xentibill\Services\Hotspot\HotspotService;
use Xentibill\Services\Hotspot\VoucherService;

/**
 * Captive portal. MikroTik's login.html redirects here with mac, ip and link-login.
 * After payment (or a valid code) we auto-submit the credentials back to link-login.
 */
final class HotspotPortalController extends Controller
{
    /** @return array{0:array<string,mixed>,1:array<string,mixed>}|null [tenant, router] */
    private function context(Request $r): ?array
    {
        $tenant = Db::get()->one("SELECT id, name, slug, phone FROM tenants WHERE slug = :s AND status = 'active'", ['s' => $r->param('slug')]);
        if ($tenant === null) {
            return null;
        }
        $router = Db::get()->one('SELECT id, name FROM routers WHERE id = :id AND tenant_id = :t', ['id' => (int) $r->param('router'), 't' => $tenant['id']]);
        return $router === null ? null : [$tenant, $router];
    }

    public static function key(int $purchaseId): string
    {
        return substr(hash_hmac('sha256', 'hs:' . $purchaseId, (string) Config::get('APP_KEY', '')), 0, 24);
    }

    private static function safeLoginUrl(string $url): string
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        return in_array($scheme, ['http', 'https'], true) ? $url : 'http://wifi.login/login';
    }

    /** @return array{link:string,mac:?string,ip:?string,dst:string} */
    private function hotspotParams(int $routerId): array
    {
        return (array) Session::get('hs_' . $routerId, []) + ['link' => 'http://wifi.login/login', 'mac' => null, 'ip' => null, 'dst' => ''];
    }

    public function show(Request $r): Response
    {
        $ctx = $this->context($r);
        if ($ctx === null) {
            return $this->notFound();
        }
        [$tenant, $router] = $ctx;
        if ($r->str('link-login') !== '' || $r->str('mac') !== '') {
            Session::put('hs_' . $router['id'], [
                'link' => self::safeLoginUrl($r->str('link-login')),
                'mac' => preg_match('/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/', $r->str('mac')) ? strtoupper($r->str('mac')) : null,
                'ip' => filter_var($r->str('ip'), FILTER_VALIDATE_IP) ?: null,
                'dst' => self::safeLoginUrl($r->str('dst')) === $r->str('dst') ? $r->str('dst') : '',
            ]);
        }
        $packages = Db::get()->all(
            "SELECT * FROM packages WHERE tenant_id = :t AND service_type = 'hotspot' AND active ORDER BY sort, price_kes",
            ['t' => $tenant['id']]
        );
        return $this->view('portal/hotspot', [
            'tenant' => $tenant,
            'router' => $router,
            'packages' => $packages,
            'error' => $r->str('error') ?: null,
        ], 'portal');
    }

    public function buy(Request $r): Response
    {
        $ctx = $this->context($r);
        if ($ctx === null) {
            return $this->notFound();
        }
        [$tenant, $router] = $ctx;
        $hs = $this->hotspotParams((int) $router['id']);
        try {
            $res = (new HotspotService())->buy((int) $tenant['id'], (int) $router['id'], $r->int('package_id'), $r->str('phone'), $hs['mac'], $hs['ip']);
        } catch (InvalidArgumentException | RuntimeException $e) {
            Session::flash('error', $e instanceof RuntimeException && !$e instanceof InvalidArgumentException
                ? 'M-Pesa is unavailable right now. Please try again or use a voucher.'
                : $e->getMessage());
            return Response::redirect("/hotspot/{$tenant['slug']}/{$router['id']}");
        }
        $id = $res['purchase_id'];
        return Response::redirect("/hotspot/{$tenant['slug']}/{$router['id']}/wait/$id/" . self::key($id));
    }

    public function wait(Request $r): Response
    {
        $ctx = $this->context($r);
        $id = (int) $r->param('purchase');
        if ($ctx === null || !hash_equals(self::key($id), $r->param('key'))) {
            return $this->notFound();
        }
        [$tenant, $router] = $ctx;
        $purchase = (new HotspotService())->purchase((int) $tenant['id'], $id);
        if ($purchase === null) {
            return $this->notFound();
        }
        if ($purchase['status'] === 'paid') {
            return $this->autologin($tenant, $router, (string) $purchase['username'], (string) $purchase['password'], (string) $purchase['expires_at']);
        }
        return $this->view('portal/wait', [
            'tenant' => $tenant,
            'router' => $router,
            'purchase' => $purchase,
            'statusUrl' => "/hotspot/{$tenant['slug']}/{$router['id']}/status/$id/" . self::key($id),
        ], 'portal');
    }

    public function status(Request $r): Response
    {
        $ctx = $this->context($r);
        $id = (int) $r->param('purchase');
        if ($ctx === null || !hash_equals(self::key($id), $r->param('key'))) {
            return Response::json(['error' => 'not found'], 404);
        }
        $p = (new HotspotService())->purchase((int) $ctx[0]['id'], $id);
        return Response::json(['status' => $p['status'] ?? 'failed', 'reason' => $p['failure_reason'] ?? null]);
    }

    public function code(Request $r): Response
    {
        $ctx = $this->context($r);
        if ($ctx === null) {
            return $this->notFound();
        }
        [$tenant, $router] = $ctx;
        $code = strtoupper(preg_replace('/\s+/', '', $r->str('code')) ?? '');
        $voucher = (new VoucherService())->findUsable((int) $tenant['id'], $code);
        if ($voucher) {
            return $this->autologin($tenant, $router, (string) $voucher['code'], (string) $voucher['code'], $voucher['expires_at']);
        }
        $purchase = (new HotspotService())->findByLoginCode((int) $tenant['id'], $code);
        if ($purchase) {
            return $this->autologin($tenant, $router, (string) $purchase['username'], (string) $purchase['password'], (string) $purchase['expires_at']);
        }
        Session::flash('error', 'That code is not valid or has expired.');
        return Response::redirect("/hotspot/{$tenant['slug']}/{$router['id']}");
    }

    /**
     * @param array<string,mixed> $tenant
     * @param array<string,mixed> $router
     */
    private function autologin(array $tenant, array $router, string $username, string $password, ?string $expires): Response
    {
        $hs = $this->hotspotParams((int) $router['id']);
        return $this->view('portal/autologin', [
            'tenant' => $tenant,
            'router' => $router,
            'action' => $hs['link'],
            'dst' => $hs['dst'],
            'username' => $username,
            'password' => $password,
            'expires' => $expires,
        ], 'portal');
    }
}
