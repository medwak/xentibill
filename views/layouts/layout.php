<?php
use Xentibill\Core\Auth;
use Xentibill\Core\Session;

$user = Auth::user();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$nav = [
    ['/dashboard', 'Dashboard', null],
    ['/subscribers', 'Subscribers', null],
    ['/sessions', 'Online now', null],
    ['/payments', 'Payments', ['owner', 'admin', 'cashier']],
    ['/vouchers', 'Vouchers', ['owner', 'admin', 'cashier']],
    ['/packages', 'Packages', null],
    ['/routers', 'Routers', ['owner', 'admin', 'technician']],
    ['/settings', 'Settings', ['owner', 'admin']],
];
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title ?? 'XentiBill') ?> · XentiBill</title>
<link rel="stylesheet" href="/assets/app.css">
</head>
<body>
<div class="app">
  <nav class="side">
    <div class="brand">XentiBill<small><?= e($user['tenant_name'] ?? '') ?></small></div>
    <?php foreach ($nav as [$href, $label, $roles]): ?>
      <?php if ($roles === null || in_array($user['role'] ?? '', $roles, true)): ?>
        <a href="<?= $href ?>" class="<?= str_starts_with($path, $href) ? 'on' : '' ?>"><?= e($label) ?></a>
      <?php endif; ?>
    <?php endforeach; ?>
    <form method="post" action="/logout"><?= csrf_field() ?><button><?= e($user['name'] ?? '') ?> · Sign out</button></form>
  </nav>
  <main class="main">
    <?php foreach (Session::pullFlash() as $f): ?>
      <div class="flash <?= e($f['type']) ?>"><?= e($f['message']) ?></div>
    <?php endforeach; ?>
    <?= $content ?>
  </main>
</div>
</body>
</html>
