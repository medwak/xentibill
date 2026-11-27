<h1>New subscriber</h1>
<p class="sub">The account starts inactive. It turns on automatically when a payment covers the package.</p>
<?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<form method="post" action="/subscribers/create">
  <?= csrf_field() ?>
  <div class="grid g2">
    <div class="card">
      <h2>Customer</h2>
      <div class="field"><label>Full name</label><input name="name" value="<?= e($old['name'] ?? '') ?>" required></div>
      <div class="field"><label>Phone (M-Pesa)</label><input name="phone" value="<?= e($old['phone'] ?? '') ?>" placeholder="0712345678">
        <div class="hint">Used for SMS receipts and to match Paybill payments.</div></div>
      <div class="field"><label>Email</label><input type="email" name="email" value="<?= e($old['email'] ?? '') ?>"></div>
      <div class="field"><label>Location</label><input name="location" value="<?= e($old['location'] ?? '') ?>" placeholder="e.g. Kahawa West, Block C"></div>
      <div class="field"><label>Account number</label><input name="account_no" value="<?= e($old['account_no'] ?? '') ?>" placeholder="Leave blank to auto-generate (XB1001…)">
        <div class="hint">Customers enter this as the Paybill account number.</div></div>
    </div>
    <div class="card">
      <h2>Internet account (optional)</h2>
      <div class="field"><label>Package</label>
        <select name="package_id">
          <option value="">— Add later —</option>
          <?php foreach ($packages as $p): ?>
            <option value="<?= (int) $p['id'] ?>" <?= (int) ($old['package_id'] ?? 0) === (int) $p['id'] ? 'selected' : '' ?>>
              <?= e(strtoupper($p['service_type']) . ' · ' . $p['name'] . ' · ' . kes($p['price_kes']) . ' / ' . fmt_minutes((int) $p['validity_minutes'])) ?>
            </option>
          <?php endforeach; ?>
        </select></div>
      <div class="field"><label>Username</label><input name="username" value="<?= e($old['username'] ?? '') ?>" placeholder="Defaults to the account number"></div>
      <div class="field"><label>Password</label><input name="password" value="<?= e($old['password'] ?? '') ?>" placeholder="Leave blank to generate"></div>
      <div class="field"><label>Router</label>
        <select name="router_id"><option value="">Any router</option>
          <?php foreach ($routers as $ro): ?><option value="<?= (int) $ro['id'] ?>"><?= e($ro['name']) ?></option><?php endforeach; ?>
        </select></div>
      <details><summary>Advanced</summary>
        <div class="field" style="margin-top:10px"><label>Static IP</label><input name="static_ip" value="<?= e($old['static_ip'] ?? '') ?>" placeholder="10.10.0.50"></div>
        <div class="field"><label>MAC address</label><input name="mac" value="<?= e($old['mac'] ?? '') ?>" placeholder="AA:BB:CC:DD:EE:FF"></div>
      </details>
    </div>
  </div>
  <button class="btn">Create subscriber</button>
</form>
