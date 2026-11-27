<?php

declare(strict_types=1);

use Xentibill\Core\Db;
use Xentibill\Services\Billing\AccountService;
use Xentibill\Services\Billing\SubscriberService;
use Xentibill\Services\Network\RouterProvisioner;
use Xentibill\Services\TenantRegistration;
use Xentibill\Services\TenantSettings;

/** @return array{tenant:int,router:int,router_ip:string,pppoe_pkg:int,hotspot_pkg:int} */
function make_tenant(string $name = 'Acme Net', string $email = 'owner@acme.test'): array
{
    $tenant = (new TenantRegistration())->register($name, 'Owner', $email, 'password123', '0712000000');
    TenantSettings::save($tenant, [
        'mpesa_type' => 'paybill',
        'mpesa_shortcode' => '174379',
        'mpesa_passkey' => 'passkey',
        'mpesa_consumer_key' => 'ck',
        'mpesa_consumer_secret' => 'cs',
    ]);
    $router = (new RouterProvisioner())->create($tenant, ['name' => 'Main tower']);
    $db = Db::get();
    return [
        'tenant' => $tenant,
        'router' => $router,
        'router_ip' => (string) $db->value('SELECT host(vpn_ip) FROM routers WHERE id = :id', ['id' => $router]),
        'pppoe_pkg' => (int) $db->value("SELECT id FROM packages WHERE tenant_id = :t AND name = 'Home 5 Mbps'", ['t' => $tenant]),
        'hotspot_pkg' => (int) $db->value("SELECT id FROM packages WHERE tenant_id = :t AND name = '1 Hour'", ['t' => $tenant]),
    ];
}

/** @return array{subscriber:int,account:int} */
function make_customer(array $t, string $phone = '0722111222', string $username = 'jane'): array
{
    $sub = (new SubscriberService())->create($t['tenant'], ['name' => 'Jane Wanjiku', 'phone' => $phone]);
    $acc = (new AccountService())->create($t['tenant'], [
        'subscriber_id' => $sub,
        'package_id' => $t['pppoe_pkg'],
        'username' => $username,
        'password' => 'secret1',
    ]);
    return ['subscriber' => $sub, 'account' => $acc];
}

function wallet(int $subscriberId): int
{
    return (int) Db::get()->value('SELECT balance_kes FROM wallets WHERE subscriber_id = :s', ['s' => $subscriberId]);
}

/** @return list<array<string,mixed>> */
function radius_rows(string $view, string $username, string $nasIp): array
{
    return Db::get()->all("SELECT attribute, value, op FROM $view WHERE username = :u AND nas_ip = :n ORDER BY attribute", ['u' => $username, 'n' => $nasIp]);
}

function radius_attr(string $view, string $username, string $nasIp, string $attr): ?string
{
    foreach (radius_rows($view, $username, $nasIp) as $r) {
        if ($r['attribute'] === $attr) {
            return $r['value'];
        }
    }
    return null;
}

function c2b(string $receipt, int $amount, string $billRef, string $msisdn = '254722111222'): array
{
    return [
        'TransactionType' => 'Pay Bill',
        'TransID' => $receipt,
        'TransTime' => date('YmdHis'),
        'TransAmount' => (string) $amount,
        'BusinessShortCode' => '174379',
        'BillRefNumber' => $billRef,
        'MSISDN' => $msisdn,
        'FirstName' => 'JANE',
    ];
}
