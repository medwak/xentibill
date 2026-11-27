<?php use Xentibill\Core\Auth; $set = fn (string $k) => !empty($s[$k]); ?>
<h1>Settings</h1>
<p class="sub">M-Pesa, SMS and staff. Secrets are stored encrypted; leave a secret field blank to keep its current value.</p>

<form method="post" action="/settings">
  <?= csrf_field() ?>
  <div class="grid g2">
    <div class="card">
      <h2>M-Pesa (Daraja)</h2>
      <div class="field"><label>Type</label><select name="mpesa_type">
        <option value="paybill" <?= ($s['mpesa_type'] ?? '') === 'paybill' ? 'selected' : '' ?>>Paybill</option>
        <option value="till" <?= ($s['mpesa_type'] ?? '') === 'till' ? 'selected' : '' ?>>Buy Goods (Till)</option>
      </select></div>
      <div class="field"><label>Shortcode</label><input name="mpesa_shortcode" value="<?= e($s['mpesa_shortcode'] ?? '') ?>">
        <div class="hint">Paybill number, or the store / head-office number for a Till.</div></div>
      <div class="field"><label>Till number (Buy Goods only)</label><input name="mpesa_till" value="<?= e($s['mpesa_till'] ?? '') ?>"></div>
      <div class="field"><label>Passkey <?= $set('mpesa_passkey') ? '<span class="badge b-active">set</span>' : '' ?></label><input name="mpesa_passkey" type="password" autocomplete="off"></div>
      <div class="field"><label>Consumer key <?= $set('mpesa_consumer_key') ? '<span class="badge b-active">set</span>' : '' ?></label><input name="mpesa_consumer_key" value="<?= e($s['mpesa_consumer_key'] ?? '') ?>" autocomplete="off"></div>
      <div class="field"><label>Consumer secret <?= $set('mpesa_consumer_secret') ? '<span class="badge b-active">set</span>' : '' ?></label><input name="mpesa_consumer_secret" type="password" autocomplete="off"></div>
      <div class="field"><label class="inline"><input type="checkbox" name="c2b_validate_accounts" value="1" <?= $set('c2b_validate_accounts') ? 'checked' : '' ?> style="width:auto"> Reject Paybill payments to unknown account numbers</label>
        <div class="hint">Requires Safaricom to enable external validation on your shortcode.</div></div>
    </div>
    <div class="card">
      <h2>SMS</h2>
      <div class="field"><label>Provider</label><select name="sms_driver">
        <option value="log" <?= ($s['sms_driver'] ?? 'log') === 'log' ? 'selected' : '' ?>>Log only (testing)</option>
        <option value="africastalking" <?= ($s['sms_driver'] ?? '') === 'africastalking' ? 'selected' : '' ?>>Africa's Talking</option>
      </select></div>
      <div class="field"><label>Username</label><input name="sms_username" value="<?= e($s['sms_username'] ?? '') ?>"></div>
      <div class="field"><label>API key <?= $set('sms_api_key') ? '<span class="badge b-active">set</span>' : '' ?></label><input name="sms_api_key" type="password" autocomplete="off"></div>
      <div class="field"><label>Sender ID</label><input name="sms_sender_id" value="<?= e($s['sms_sender_id'] ?? '') ?>" placeholder="optional"></div>
    </div>
  </div>
  <button class="btn">Save settings</button>
</form>

<div class="card" style="margin-top:18px">
  <h2>Payment links</h2>
  <table>
    <tr><td>Customer self-service payment page</td><td><a href="<?= e($urls['selfservice']) ?>" target="_blank"><?= e($urls['selfservice']) ?></a></td></tr>
    <tr><td>STK callback</td><td><code><?= e($urls['stk']) ?></code></td></tr>
    <tr><td>C2B confirmation</td><td><code><?= e($urls['confirmation']) ?></code></td></tr>
    <tr><td>C2B validation</td><td><code><?= e($urls['validation']) ?></code></td></tr>
  </table>
  <form method="post" action="/settings/register-c2b" style="margin-top:12px"><?= csrf_field() ?><button class="btn ghost">Register C2B URLs with Safaricom</button></form>
  <p class="hint">Do this once after saving your credentials so Paybill/Till payments reach XentiBill. Callback URLs must be public HTTPS.</p>
</div>

<div class="card">
  <h2>Staff</h2>
  <table><tr><th>Name</th><th>Email</th><th>Role</th><th>Last login</th></tr>
    <?php foreach ($users as $u): ?><tr><td><?= e($u['name']) ?></td><td><?= e($u['email']) ?></td><td><?= e($u['role']) ?></td><td><?= fmt_dt($u['last_login_at']) ?></td></tr><?php endforeach; ?>
  </table>
  <?php if (Auth::can('owner')): ?>
  <form method="post" action="/settings/users" class="grid g4" style="margin-top:14px">
    <?= csrf_field() ?>
    <div><label>Name</label><input name="name"></div>
    <div><label>Email</label><input name="email" type="email" required></div>
    <div><label>Role</label><select name="role">
      <option value="admin">Admin (everything except staff)</option><option value="cashier">Cashier (payments, subscribers)</option>
      <option value="technician">Technician (routers, sessions)</option><option value="support">Support (view only)</option></select></div>
    <div><label>Password</label><input name="password" type="password" minlength="8" required></div>
    <div><button class="btn">Add staff</button></div>
  </form>
  <?php endif; ?>
</div>
