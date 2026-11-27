<?php use Xentibill\Core\Session; ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($tenant['name'] ?? 'WiFi') ?></title>
<link rel="stylesheet" href="/assets/app.css">
</head>
<body>
<div class="portal">
  <?php foreach (Session::pullFlash() as $f): ?>
    <div class="flash <?= e($f['type']) ?>"><?= e($f['message']) ?></div>
  <?php endforeach; ?>
  <?= $content ?>
  <?php if (!empty($tenant['phone'])): ?>
    <p class="muted" style="text-align:center;margin-top:24px">Help: <?= e($tenant['phone']) ?></p>
  <?php endif; ?>
</div>
</body>
</html>
