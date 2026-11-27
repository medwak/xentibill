<?php $base = '/hotspot/' . rawurlencode($tenant['slug']) . '/' . (int) $router['id']; ?>
<h1><?= e($tenant['name']) ?> WiFi</h1>
<p class="sub" style="text-align:center">Choose a plan and pay with M-Pesa. You'll be online in seconds.</p>
<?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>

<?php if ($packages): ?>
<form method="post" action="<?= $base ?>/buy" class="card">
  <?= csrf_field() ?>
  <div class="plans">
    <?php foreach ($packages as $i => $p): ?>
      <label class="plan">
        <input type="radio" name="package_id" value="<?= (int) $p['id'] ?>" <?= $i === 0 ? 'checked' : '' ?>>
        <span><strong><?= e($p['name']) ?></strong><br><span class="muted"><?= fmt_speed((int) $p['rate_down_kbps']) ?><?= (int) $p['device_limit'] > 1 ? ' · ' . (int) $p['device_limit'] . ' devices' : '' ?></span></span>
        <span class="price"><?= kes($p['price_kes']) ?></span>
      </label>
    <?php endforeach; ?>
  </div>
  <div class="field" style="margin-top:14px"><label>M-Pesa number</label><input name="phone" inputmode="tel" placeholder="0712 345 678" required></div>
  <button class="btn" style="width:100%;padding:12px">Pay with M-Pesa</button>
</form>
<?php endif; ?>

<form method="post" action="<?= $base ?>/code" class="card">
  <?= csrf_field() ?>
  <h2>Have a voucher or login code?</h2>
  <div class="inline"><input name="code" placeholder="Enter code" autocapitalize="characters" style="flex:1" required><button class="btn ghost">Connect</button></div>
  <p class="hint">Bought on another device? Enter the login code from your SMS receipt.</p>
</form>
