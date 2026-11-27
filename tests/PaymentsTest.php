<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures.php';

use Xentibill\Core\Db;
use Xentibill\Core\HttpClient;
use Xentibill\Jobs\Queue;
use Xentibill\Jobs\Tasks;
use Xentibill\Services\Hotspot\HotspotService;
use Xentibill\Services\Payments\Daraja;
use Xentibill\Services\Payments\PaymentService;

/** Fake Daraja: token + STK push succeed. Records requests. */
function fake_daraja(array &$log): void
{
    HttpClient::fake(function (string $method, string $url, array $headers, ?string $body) use (&$log) {
        $log[] = ['url' => $url, 'body' => $body ? json_decode($body, true) : null];
        if (str_contains($url, '/oauth/')) {
            return ['status' => 200, 'body' => '{"access_token":"tok","expires_in":"3599"}'];
        }
        if (str_contains($url, '/stkpush/')) {
            return ['status' => 200, 'body' => '{"MerchantRequestID":"m1","CheckoutRequestID":"ws_CO_' . count($log) . '","ResponseCode":"0","ResponseDescription":"Success"}'];
        }
        return ['status' => 404, 'body' => '{}'];
    });
}

function stk_success(string $checkoutId, int $amount, string $receipt): array
{
    return ['Body' => ['stkCallback' => [
        'MerchantRequestID' => 'm1',
        'CheckoutRequestID' => $checkoutId,
        'ResultCode' => 0,
        'ResultDesc' => 'The service request is processed successfully.',
        'CallbackMetadata' => ['Item' => [
            ['Name' => 'Amount', 'Value' => $amount],
            ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt],
            ['Name' => 'TransactionDate', 'Value' => 20261127101500],
            ['Name' => 'PhoneNumber', 'Value' => 254722111222],
        ]],
    ]]];
}

return [
    'C2B paybill payment matches account number and renews' => function () {
        $t = make_tenant();
        $c = make_customer($t);
        $no = Db::get()->value('SELECT account_no FROM subscribers WHERE id = :id', ['id' => $c['subscriber']]);
        $id = (new PaymentService())->handleC2bConfirmation($t['tenant'], c2b('QKX1', 1500, strtolower((string) $no)));
        T::true($id > 0);
        T::eq('applied', Db::get()->value('SELECT status FROM payments WHERE id = :id', ['id' => $id]));
        T::eq('active', Db::get()->value('SELECT status FROM service_accounts WHERE id = :id', ['id' => $c['account']]));
    },

    'C2B with username as reference also matches' => function () {
        $t = make_tenant();
        $c = make_customer($t);
        (new PaymentService())->handleC2bConfirmation($t['tenant'], c2b('QKX2', 1500, 'JANE', '254700000000'));
        T::eq('active', Db::get()->value('SELECT status FROM service_accounts WHERE id = :id', ['id' => $c['account']]));
    },

    'replayed callback never credits twice' => function () {
        $t = make_tenant();
        $c = make_customer($t);
        $svc = new PaymentService();
        $svc->handleC2bConfirmation($t['tenant'], c2b('QKX3', 1500, 'XB1001'));
        $second = $svc->handleC2bConfirmation($t['tenant'], c2b('QKX3', 1500, 'XB1001'));
        T::eq(null, $second);
        T::eq(1, (int) Db::get()->value('SELECT count(*) FROM payments'));
        T::eq(1, (int) Db::get()->value("SELECT count(*) FROM wallet_ledger WHERE kind = 'topup'"));
        // applying the same payment again is a no-op
        $pid = (int) Db::get()->value('SELECT id FROM payments');
        $svc->apply($pid);
        T::eq(1, (int) Db::get()->value("SELECT count(*) FROM wallet_ledger WHERE kind = 'topup'"));
    },

    'unknown reference goes to unmatched queue, assign applies it' => function () {
        $t = make_tenant();
        $c = make_customer($t);
        $svc = new PaymentService();
        $id = $svc->handleC2bConfirmation($t['tenant'], c2b('QKX4', 1500, 'NOPE', '254799999999'));
        T::eq('unmatched', Db::get()->value('SELECT status FROM payments WHERE id = :id', ['id' => $id]));
        $svc->assign($t['tenant'], (int) $id, $c['subscriber']);
        T::eq('applied', Db::get()->value('SELECT status FROM payments WHERE id = :id', ['id' => $id]));
        T::eq('active', Db::get()->value('SELECT status FROM service_accounts WHERE id = :id', ['id' => $c['account']]));
    },

    'reconcile matches a payment once the subscriber exists' => function () {
        $t = make_tenant();
        $svc = new PaymentService();
        $id = $svc->handleC2bConfirmation($t['tenant'], c2b('QKX5', 1500, 'XB1001', '254799999999'));
        T::eq('unmatched', Db::get()->value('SELECT status FROM payments WHERE id = :id', ['id' => $id]));
        $c = make_customer($t); // gets XB1001
        T::eq(1, (new Tasks())->reconcile());
        T::eq('active', Db::get()->value('SELECT status FROM service_accounts WHERE id = :id', ['id' => $c['account']]));
    },

    'tenant A cannot see tenant B STK callback' => function () {
        $a = make_tenant('Alpha', 'a@a.test');
        $b = make_tenant('Beta', 'b@b.test');
        $svc = new PaymentService();
        $svc->recordStkRequest($a['tenant'], 'ws_CO_A', '254722111222', 50, 'X');
        T::eq(null, $svc->handleStkCallback($b['tenant'], stk_success('ws_CO_A', 50, 'R1')));
        T::eq('pending', Db::get()->value("SELECT status FROM payments WHERE checkout_request_id = 'ws_CO_A'"));
    },

    'hotspot purchase: STK push, callback, RADIUS login, SMS code' => function () {
        $t = make_tenant();
        $log = [];
        fake_daraja($log);
        $r = (new HotspotService())->buy($t['tenant'], $t['router'], $t['hotspot_pkg'], '0722 111 222', 'AA:BB:CC:DD:EE:FF', '10.5.0.10');
        $stk = end($log)['body'];
        T::eq('CustomerPayBillOnline', $stk['TransactionType']);
        T::eq(10, $stk['Amount']);
        T::eq('254722111222', $stk['PartyA']);
        T::true(str_starts_with($stk['CallBackURL'], 'https://billing.example.com/callbacks/mpesa/stk/' . $t['tenant'] . '/'));
        T::eq(base64_encode('174379passkey' . $stk['Timestamp']), $stk['Password']);

        $h = Db::get()->one('SELECT * FROM hotspot_purchases WHERE id = :id', ['id' => $r['purchase_id']]);
        T::eq([], radius_rows('radius_check', $h['username'], $t['router_ip']), 'not online before paying');

        $checkout = (string) Db::get()->value('SELECT checkout_request_id FROM payments WHERE id = :id', ['id' => $r['payment_id']]);
        (new PaymentService())->handleStkCallback($t['tenant'], stk_success($checkout, 10, 'RKT9'));

        T::eq('paid', Db::get()->value('SELECT status FROM hotspot_purchases WHERE id = :id', ['id' => $r['purchase_id']]));
        T::eq($h['password'], radius_attr('radius_check', $h['username'], $t['router_ip'], 'Cleartext-Password'));
        $timeout = (int) radius_attr('radius_reply', $h['username'], $t['router_ip'], 'Session-Timeout');
        T::true($timeout > 3590 && $timeout <= 3600, 'one hour');
        T::eq(1, (int) Db::get()->value('SELECT count(*) FROM messages WHERE body LIKE :b', ['b' => '%' . $h['username'] . '%']));
    },

    'failed STK marks purchase failed' => function () {
        $t = make_tenant();
        $log = [];
        fake_daraja($log);
        $r = (new HotspotService())->buy($t['tenant'], $t['router'], $t['hotspot_pkg'], '0722111222', null, null);
        $checkout = (string) Db::get()->value('SELECT checkout_request_id FROM payments WHERE id = :id', ['id' => $r['payment_id']]);
        (new PaymentService())->handleStkCallback($t['tenant'], ['Body' => ['stkCallback' => [
            'CheckoutRequestID' => $checkout, 'ResultCode' => 1032, 'ResultDesc' => 'Request cancelled by user',
        ]]]);
        T::eq('failed', Db::get()->value('SELECT status FROM hotspot_purchases WHERE id = :id', ['id' => $r['purchase_id']]));
        T::eq('Request cancelled by user', Db::get()->value('SELECT failure_reason FROM payments WHERE id = :id', ['id' => $r['payment_id']]));
    },

    'hotspot STK attempts are rate limited' => function () {
        $t = make_tenant();
        $log = [];
        fake_daraja($log);
        $svc = new HotspotService();
        for ($i = 0; $i < 3; $i++) {
            $svc->buy($t['tenant'], $t['router'], $t['hotspot_pkg'], '0722111222', null, null);
        }
        T::throws(fn () => $svc->buy($t['tenant'], $t['router'], $t['hotspot_pkg'], '0722111222', null, null), 'Too many attempts');
    },

    'till numbers use BuyGoods with till as PartyB' => function () {
        $log = [];
        fake_daraja($log);
        (new Daraja([
            'mpesa_type' => 'till', 'mpesa_shortcode' => '600000', 'mpesa_till' => '5000123',
            'mpesa_passkey' => 'pk', 'mpesa_consumer_key' => 'ck2', 'mpesa_consumer_secret' => 'cs',
        ]))->stkPush('254722111222', 50, 'ACC', 'desc', 'https://x/cb');
        $body = end($log)['body'];
        T::eq('CustomerBuyGoodsOnline', $body['TransactionType']);
        T::eq('5000123', $body['PartyB']);
        T::eq('600000', $body['BusinessShortCode']);
    },

    'queued jobs run through the worker' => function () {
        Queue::$sync = false;
        $t = make_tenant();
        $c = make_customer($t);
        (new PaymentService())->handleC2bConfirmation($t['tenant'], c2b('QKX9', 1500, 'XB1001'));
        T::eq('confirmed', Db::get()->value('SELECT status FROM payments'));
        $n = Xentibill\Jobs\Worker::run('default', 0, true);
        T::true($n >= 2, 'apply_payment + send_sms');
        T::eq('applied', Db::get()->value('SELECT status FROM payments'));
        T::eq('sent', Db::get()->value('SELECT status FROM messages LIMIT 1'));
    },
];
