<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures.php';

use Xentibill\Core\Db;
use Xentibill\Services\Hotspot\VoucherService;
use Xentibill\Services\Network\RouterOsApi;
use Xentibill\Services\Network\RouterProvisioner;
use Xentibill\Services\Network\WireGuard;

return [
    'routers get sequential VPN IPs after the hub' => function () {
        $t = make_tenant();
        $second = (new RouterProvisioner())->create($t['tenant'], ['name' => 'Second']);
        T::eq('10.100.0.2', $t['router_ip']);
        T::eq('10.100.0.3', Db::get()->value('SELECT host(vpn_ip) FROM routers WHERE id = :id', ['id' => $second]));
    },

    'NAS view exposes routers to FreeRADIUS' => function () {
        $t = make_tenant();
        $nas = Db::get()->one('SELECT * FROM radius_nas WHERE id = :id', ['id' => $t['router']]);
        T::eq('10.100.0.2', $nas['nasname']);
        T::eq(24, strlen($nas['secret']));
    },

    'provisioning script contains tunnel, radius and services' => function () {
        $t = make_tenant();
        $router = Db::get()->one('SELECT * FROM routers WHERE id = :id', ['id' => $t['router']]);
        $script = (new RouterProvisioner())->script($router, 'acme-net');
        foreach ([
            '/interface wireguard add name=xentibill-wg',
            'endpoint-address=vpn.example.com',
            '/ip address add address=10.100.0.2/16 interface=xentibill-wg',
            'service=ppp,hotspot src-address=10.100.0.2',
            '/radius incoming set accept=yes port=3799',
            '/ip pool add name=xb-pppoe-pool ranges=10.10.0.2-10.10.15.254',
            'local-address=10.10.0.1',
            '/ip pool add name=xb-hs-pool ranges=10.5.0.2-10.5.3.254',
            'dst-host=billing.example.com',
            '/tool fetch url="https://billing.example.com/mikrotik/' . $t['router'] . '/',
        ] as $needle) {
            T::true(str_contains($script, $needle), "script should contain: $needle");
        }
        T::true(str_contains($script, $router['radius_secret']));
    },

    'wireguard keys are valid curve25519 pairs' => function () {
        $k = WireGuard::keypair();
        T::eq(44, strlen($k['private']));
        T::eq($k['public'], WireGuard::publicFromPrivate($k['private']));
        $t = make_tenant();
        T::true(str_contains(WireGuard::hubPeers(), 'AllowedIPs = 10.100.0.2/32'));
    },

    'cidr helpers' => function () {
        T::eq(['gateway' => '10.5.0.1', 'first' => '10.5.0.2', 'last' => '10.5.3.254', 'network' => '10.5.0.0', 'prefix' => 22], (function () {
            $p = RouterProvisioner::poolFor('10.5.0.0/22');
            return ['gateway' => $p['gateway'], 'first' => $p['first'], 'last' => $p['last'], 'network' => $p['network'], 'prefix' => $p['prefix']];
        })());
        T::eq(null, RouterProvisioner::parseCidr('10.5.0.0'));
    },

    'routeros api length encoding round trips' => function () {
        T::eq("\x05", RouterOsApi::encodeLength(5));
        T::eq("\x80\x80", RouterOsApi::encodeLength(0x80));
        T::eq("\xC0\x40\x00", RouterOsApi::encodeLength(0x4000));
        T::eq(['name' => 'admin', 'x' => 'a=b'], RouterOsApi::parseAttributes(['=name=admin', '=x=a=b', '.tag=1']));
    },

    'voucher: unused gets full validity, first login starts the clock' => function () {
        $t = make_tenant();
        $batch = (new VoucherService())->generate($t['tenant'], $t['hotspot_pkg'], 5, 'AB', 6);
        $codes = array_column(Db::get()->all('SELECT code FROM vouchers WHERE batch_id = :b', ['b' => $batch]), 'code');
        T::eq(5, count(array_unique($codes)));
        T::true(str_starts_with($codes[0], 'AB') && strlen($codes[0]) === 8);
        $code = $codes[0];
        T::eq('3600', radius_attr('radius_reply', $code, $t['router_ip'], 'Session-Timeout'));
        T::eq($code, radius_attr('radius_check', $code, $t['router_ip'], 'Cleartext-Password'));

        // RADIUS accounting start from the router -> trigger activates the voucher
        Db::get()->exec(
            "INSERT INTO radacct (acctsessionid, acctuniqueid, username, nasipaddress, acctstarttime)
             VALUES ('s1', 'u1', :c, :ip, now() - interval '10 minutes')",
            ['c' => $code, 'ip' => $t['router_ip']]
        );
        $v = Db::get()->one('SELECT * FROM vouchers WHERE code = :c', ['c' => $code]);
        T::eq('active', $v['status']);
        $left = (int) radius_attr('radius_reply', $code, $t['router_ip'], 'Session-Timeout');
        T::true($left > 2990 && $left <= 3000, 'about 50 minutes left');
        T::eq('online', Db::get()->value('SELECT status FROM routers WHERE id = :id', ['id' => $t['router']]));
    },

    'expired voucher is rejected' => function () {
        $t = make_tenant();
        (new VoucherService())->generate($t['tenant'], $t['hotspot_pkg'], 1);
        Db::get()->exec("UPDATE vouchers SET status = 'active', expires_at = now() - interval '1 second'");
        $code = (string) Db::get()->value('SELECT code FROM vouchers');
        T::eq([], radius_rows('radius_check', $code, $t['router_ip']));
        (new Xentibill\Jobs\Tasks())->expiry();
        T::eq('expired', Db::get()->value('SELECT status FROM vouchers'));
    },

    'suspended tenant cannot authenticate anyone' => function () {
        $t = make_tenant();
        (new VoucherService())->generate($t['tenant'], $t['hotspot_pkg'], 1);
        Db::get()->exec("UPDATE tenants SET status = 'suspended'");
        T::eq(0, (int) Db::get()->value('SELECT count(*) FROM radius_check'));
        T::eq(0, (int) Db::get()->value('SELECT count(*) FROM radius_nas'));
    },
];
