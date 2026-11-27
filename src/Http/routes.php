<?php

declare(strict_types=1);

use Xentibill\Core\Router;
use Xentibill\Http\Controllers\AuthController;
use Xentibill\Http\Controllers\DashboardController;
use Xentibill\Http\Controllers\HotspotPortalController;
use Xentibill\Http\Controllers\MikrotikController;
use Xentibill\Http\Controllers\MpesaCallbackController;
use Xentibill\Http\Controllers\PackageController;
use Xentibill\Http\Controllers\PaymentController;
use Xentibill\Http\Controllers\RouterController;
use Xentibill\Http\Controllers\SelfServiceController;
use Xentibill\Http\Controllers\SessionController;
use Xentibill\Http\Controllers\SettingsController;
use Xentibill\Http\Controllers\SubscriberController;
use Xentibill\Http\Controllers\VoucherController;

$public = ['auth' => false];
$webhook = ['auth' => false, 'csrf' => false];
$managers = ['roles' => ['owner', 'admin']];
$money = ['roles' => ['owner', 'admin', 'cashier']];
$network = ['roles' => ['owner', 'admin', 'technician']];

$r = new Router();

// Auth
$r->get('/', [AuthController::class, 'home'], $public);
$r->get('/login', [AuthController::class, 'loginForm'], $public);
$r->post('/login', [AuthController::class, 'login'], $public);
$r->post('/logout', [AuthController::class, 'logout']);
$r->get('/register', [AuthController::class, 'registerForm'], $public);
$r->post('/register', [AuthController::class, 'register'], $public);

// M-Pesa webhooks (token in the URL identifies and authenticates the tenant)
$r->post('/callbacks/mpesa/stk/{tenant}/{token}', [MpesaCallbackController::class, 'stk'], $webhook);
$r->post('/callbacks/mpesa/c2b/validation/{tenant}/{token}', [MpesaCallbackController::class, 'validation'], $webhook);
$r->post('/callbacks/mpesa/c2b/confirmation/{tenant}/{token}', [MpesaCallbackController::class, 'confirmation'], $webhook);

// Files fetched by routers
$r->get('/mikrotik/{router}/{token}/provision.rsc', [MikrotikController::class, 'script'], $public);
$r->get('/mikrotik/{router}/{token}/login.html', [MikrotikController::class, 'loginHtml'], $public);

// Hotspot captive portal
$r->get('/hotspot/{slug}/{router}', [HotspotPortalController::class, 'show'], $public);
$r->post('/hotspot/{slug}/{router}/buy', [HotspotPortalController::class, 'buy'], $public);
$r->get('/hotspot/{slug}/{router}/wait/{purchase}/{key}', [HotspotPortalController::class, 'wait'], $public);
$r->get('/hotspot/{slug}/{router}/status/{purchase}/{key}', [HotspotPortalController::class, 'status'], $public);
$r->post('/hotspot/{slug}/{router}/code', [HotspotPortalController::class, 'code'], $public);

// Subscriber self-service payments
$r->get('/pay/{slug}', [SelfServiceController::class, 'show'], $public);
$r->post('/pay/{slug}', [SelfServiceController::class, 'pay'], $public);
$r->get('/pay/{slug}/status/{payment}/{key}', [SelfServiceController::class, 'status'], $public);

// Dashboard
$r->get('/dashboard', [DashboardController::class, 'index']);

// Subscribers & accounts
$r->get('/subscribers', [SubscriberController::class, 'index']);
$r->get('/subscribers/create', [SubscriberController::class, 'create'], $money);
$r->post('/subscribers/create', [SubscriberController::class, 'store'], $money);
$r->get('/subscribers/{id}', [SubscriberController::class, 'show']);
$r->post('/subscribers/{id}/edit', [SubscriberController::class, 'update'], $money);
$r->post('/subscribers/{id}/accounts', [SubscriberController::class, 'addAccount'], $money);
$r->post('/subscribers/{id}/payment', [SubscriberController::class, 'cashPayment'], $money);
$r->post('/subscribers/{id}/stk', [SubscriberController::class, 'stkPrompt'], $money);
$r->post('/accounts/{id}/action', [SubscriberController::class, 'accountAction'], $money);

// Packages
$r->get('/packages', [PackageController::class, 'index']);
$r->get('/packages/create', [PackageController::class, 'create'], $managers);
$r->post('/packages/create', [PackageController::class, 'store'], $managers);
$r->get('/packages/{id}/edit', [PackageController::class, 'edit'], $managers);
$r->post('/packages/{id}/edit', [PackageController::class, 'update'], $managers);

// Routers
$r->get('/routers', [RouterController::class, 'index'], $network);
$r->get('/routers/create', [RouterController::class, 'create'], $network);
$r->post('/routers/create', [RouterController::class, 'store'], $network);
$r->get('/routers/{id}', [RouterController::class, 'show'], $network);
$r->get('/routers/{id}/script', [RouterController::class, 'download'], $network);

// Payments
$r->get('/payments', [PaymentController::class, 'index'], $money);
$r->post('/payments/{id}/assign', [PaymentController::class, 'assign'], $money);

// Vouchers
$r->get('/vouchers', [VoucherController::class, 'index'], $money);
$r->post('/vouchers', [VoucherController::class, 'generate'], $money);
$r->get('/vouchers/batch/{id}/print', [VoucherController::class, 'print'], $money);
$r->get('/vouchers/batch/{id}/csv', [VoucherController::class, 'csv'], $money);

// Live sessions
$r->get('/sessions', [SessionController::class, 'index']);
$r->post('/sessions/disconnect', [SessionController::class, 'disconnect'], $network);

// Settings & staff
$r->get('/settings', [SettingsController::class, 'index'], $managers);
$r->post('/settings', [SettingsController::class, 'save'], $managers);
$r->post('/settings/register-c2b', [SettingsController::class, 'registerC2b'], $managers);
$r->post('/settings/users', [SettingsController::class, 'addUser'], ['roles' => ['owner']]);

return $r;
