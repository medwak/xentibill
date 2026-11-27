<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures.php';

use Xentibill\Core\Db;
use Xentibill\Jobs\Tasks;
use Xentibill\Services\Billing\AccountService;
use Xentibill\Services\Billing\SubscriberService;
use Xentibill\Services\Payments\PaymentService;

return [
    'new account is not online until paid' => function () {
        $t = make_tenant();
        $c = make_customer($t);
        T::eq([], radius_rows('radius_check', 'jane', $t['router_ip']));
    },

    'cash payment credits wallet, renews and puts user in RADIUS' => function () {
        $t = make_tenant();
        $c = make_customer($t);
        (new PaymentService())->recordManual($t['tenant'], $c['subscriber'], 2000, null);
        T::eq(500, wallet($c['subscriber']), 'leftover after 1500 package');
        $acc = Db::get()->one('SELECT * FROM service_accounts WHERE id = :id', ['id' => $c['account']]);
        T::eq('active', $acc['status']);
        $left = strtotime($acc['expires_at']) - time();
        T::true($left > 30 * 86400 - 60 && $left <= 30 * 86400, 'expires in 30 days');
        T::eq('secret1', radius_attr('radius_check', 'jane', $t['router_ip'], 'Cleartext-Password'));
        T::eq('1', radius_attr('radius_check', 'jane', $t['router_ip'], 'Simultaneous-Use'));
        T::eq('5120k/5120k', radius_attr('radius_reply', 'jane', $t['router_ip'], 'Mikrotik-Rate-Limit'));
        $timeout = (int) radius_attr('radius_reply', 'jane', $t['router_ip'], 'Session-Timeout');
        T::true(abs($timeout - $left) <= 2, 'Session-Timeout = seconds to expiry');
        $inv = Db::get()->value('SELECT count(*) FROM invoices WHERE service_account_id = :id', ['id' => $c['account']]);
        T::eq(1, (int) $inv);
    },

    'insufficient payment stays in wallet without renewing' => function () {
        $t = make_tenant();
        $c = make_customer($t);
        (new PaymentService())->recordManual($t['tenant'], $c['subscriber'], 1000, null);
        T::eq(1000, wallet($c['subscriber']));
        T::eq('expired', Db::get()->value('SELECT status FROM service_accounts WHERE id = :id', ['id' => $c['account']]));
        (new PaymentService())->recordManual($t['tenant'], $c['subscriber'], 500, null);
        T::eq(0, wallet($c['subscriber']));
        T::eq('active', Db::get()->value('SELECT status FROM service_accounts WHERE id = :id', ['id' => $c['account']]));
    },

    'early renewal extends from current expiry, not from now' => function () {
        $t = make_tenant();
        $c = make_customer($t);
        $db = Db::get();
        $db->exec("UPDATE service_accounts SET status = 'active', expires_at = now() + interval '2 days' WHERE id = :id", ['id' => $c['account']]);
        (new PaymentService())->recordManual($t['tenant'], $c['subscriber'], 1500, null);
        $left = strtotime((string) $db->value('SELECT expires_at FROM service_accounts WHERE id = :id', ['id' => $c['account']])) - time();
        T::true($left > 32 * 86400 - 60 && $left <= 32 * 86400, 'expiry = old expiry + 30 days');
    },

    'other tenant router never sees the user' => function () {
        $a = make_tenant('Alpha', 'a@a.test');
        $b = make_tenant('Beta', 'b@b.test');
        $ca = make_customer($a, '0722111222', 'john');
        $cb = make_customer($b, '0733111222', 'john'); // same username, different ISP
        (new PaymentService())->recordManual($a['tenant'], $ca['subscriber'], 1500, null);
        T::eq('secret1', radius_attr('radius_check', 'john', $a['router_ip'], 'Cleartext-Password'));
        T::eq([], radius_rows('radius_check', 'john', $b['router_ip']), 'Beta is unpaid and must not authenticate');
    },

    'suspended account drops out of RADIUS and unsuspend restores it' => function () {
        $t = make_tenant();
        $c = make_customer($t);
        (new PaymentService())->recordManual($t['tenant'], $c['subscriber'], 1500, null);
        $svc = new AccountService();
        $svc->suspend($t['tenant'], $c['account']);
        T::eq([], radius_rows('radius_check', 'jane', $t['router_ip']));
        $svc->unsuspend($t['tenant'], $c['account']);
        T::true(radius_attr('radius_check', 'jane', $t['router_ip'], 'Cleartext-Password') === 'secret1');
    },

    'expiry task expires unpaid accounts and auto-renews funded ones' => function () {
        $t = make_tenant();
        $c1 = make_customer($t, '0722111222', 'unpaid');
        $c2 = make_customer($t, '0722333444', 'funded');
        $db = Db::get();
        $db->exec("UPDATE service_accounts SET status = 'active', expires_at = now() - interval '1 minute'");
        $db->exec('UPDATE wallets SET balance_kes = 1500 WHERE subscriber_id = :s', ['s' => $c2['subscriber']]);
        $r = (new Tasks())->expiry();
        T::eq(['renewed' => 1, 'expired' => 1], $r);
        T::eq('expired', $db->value('SELECT status FROM service_accounts WHERE id = :id', ['id' => $c1['account']]));
        T::eq('active', $db->value('SELECT status FROM service_accounts WHERE id = :id', ['id' => $c2['account']]));
        T::eq(1, (int) $db->value("SELECT count(*) FROM messages WHERE body LIKE '%has expired%'"));
    },

    'static IP and FUP rate show in reply attributes' => function () {
        $t = make_tenant();
        $c = make_customer($t);
        $db = Db::get();
        $db->exec('UPDATE packages SET fup_up_kbps = 1024, fup_down_kbps = 1024, data_cap_mb = 1 WHERE id = :id', ['id' => $t['pppoe_pkg']]);
        $db->exec("UPDATE service_accounts SET static_ip = '10.10.5.5' WHERE id = :id", ['id' => $c['account']]);
        (new PaymentService())->recordManual($t['tenant'], $c['subscriber'], 1500, null);
        T::eq('10.10.5.5', radius_attr('radius_reply', 'jane', $t['router_ip'], 'Framed-IP-Address'));
        // 2 MB of traffic this period puts the user over a 1 MB cap
        $db->exec(
            "INSERT INTO radacct (acctsessionid, acctuniqueid, username, nasipaddress, acctstarttime, acctinputoctets, acctoutputoctets)
             VALUES ('s1', 'u1', 'jane', :ip, now(), 1048576, 1048576)",
            ['ip' => $t['router_ip']]
        );
        T::eq(1, (new Tasks())->fup());
        T::eq('1024k/1024k', radius_attr('radius_reply', 'jane', $t['router_ip'], 'Mikrotik-Rate-Limit'));
    },

    'reminders are sent once per window' => function () {
        $t = make_tenant();
        $c = make_customer($t);
        Db::get()->exec("UPDATE service_accounts SET status = 'active', expires_at = now() + interval '20 hours'");
        $tasks = new Tasks();
        T::eq(2, $tasks->reminders(), '3-day and 1-day windows both match at 20h');
        T::eq(0, $tasks->reminders(), 'second run sends nothing');
    },

    'account numbers increment and duplicate usernames are refused' => function () {
        $t = make_tenant();
        $svc = new SubscriberService();
        $a = $svc->create($t['tenant'], ['name' => 'A']);
        $b = $svc->create($t['tenant'], ['name' => 'B']);
        $nos = array_column(Db::get()->all('SELECT account_no FROM subscribers ORDER BY id'), 'account_no');
        T::eq(['XB1001', 'XB1002'], $nos);
        (new AccountService())->create($t['tenant'], ['subscriber_id' => $a, 'package_id' => $t['pppoe_pkg'], 'username' => 'same']);
        T::throws(fn () => (new AccountService())->create($t['tenant'], ['subscriber_id' => $b, 'package_id' => $t['pppoe_pkg'], 'username' => 'same']), 'already in use');
    },

    'phone numbers normalise' => function () {
        T::eq('254712345678', normalize_phone('0712 345 678'));
        T::eq('254712345678', normalize_phone('+254712345678'));
        T::eq('254110345678', normalize_phone('0110345678'));
        T::eq(null, normalize_phone('12345'));
    },
];
