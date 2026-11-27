<?php use Xentibill\Core\Auth; $canMoney = Auth::can('owner', 'admin', 'cashier'); ?>
<div class="topbar">
  <div><h1><?= e($sub['name']) ?></h1>
    <p class="sub">Account <code><?= e($sub['account_no']) ?></code> · <?= e($sub['phone'] ?? 'no phone') ?><?= $sub['location'] ? ' · ' . e($sub['location']) : '' ?></p></div>
  <div class="stat" style="min-width:180px"><div class="l">Wallet balance</div><div class="v"><?= kes($balance) ?></div></div>
</div>

<div class="card">
  <h2>Internet accounts</h2>
  <?php if (!$accounts): ?><p class="muted">No accounts yet. Add one below.</p><?php endif; ?>
  <?php foreach ($accounts as $a): ?>
    <div style="border:1px solid var(--line);border-radius:8px;padding:14px;margin-bottom:12px">
      <div class="inline" style="justify-content:space-between">
        <div>
          <strong><?= e($a['username']) ?></strong>
          <span class="badge b-<?= e($a['status']) ?>"><?= e($a['status']) ?></span>
          <?php if ((int) $a['online'] > 0): ?><span class="badge b-online">online</span><?php endif; ?>
          <?php if ($a['fup_active']): ?><span class="badge b-pending">FUP</span><?php endif; ?>
          <div class="muted" style="margin-top:4px">
            <?= e(strtoupper($a['service_type'])) ?> · <?= e($a['package_name']) ?> (<?= kes($a['price_kes']) ?>) ·
            Expires <?= fmt_dt($a['expires_at']) ?> · Router: <?= e($a['router_name'] ?? 'any') ?> ·
            Password <code><?= e($a['password']) ?></code> · Auto-renew <?= $a['auto_renew'] ? 'on' : 'off' ?>
            <?= $a['static_ip'] ? ' · IP ' . e($a['static_ip']) : '' ?>
          </div>
        </div>
      </div>
      <?php if ($canMoney): ?>
      <div class="inline" style="margin-top:10px">
        <?php $act = fn (string $action, string $label, string $cls = 'ghost', string $extra = '') => '<form method="post" action="/accounts/' . (int) $a['id'] . '/action" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="' . $action . '">' . $extra . '<button class="btn sm ' . $cls . '">' . $label . '</button></form>'; ?>
        <?= $act('renew', 'Renew from wallet') ?>
        <?= $act('disconnect', 'Disconnect') ?>
        <?= $a['status'] === 'suspended' ? $act('unsuspend', 'Unsuspend') : $act('suspend', 'Suspend', 'danger') ?>
        <?= $act('extend', 'Extend free', 'ghost', '<input type="number" name="days" value="1" min="1" max="365" style="width:70px"> days') ?>
        <?= $act('autorenew', $a['auto_renew'] ? 'Turn auto-renew off' : 'Turn auto-renew on') ?>
        <?php
          $opts = '';
          foreach ($packages as $p) {
              if ($p['service_type'] === $a['service_type']) {
                  $opts .= '<option value="' . (int) $p['id'] . '"' . ((int) $p['id'] === (int) $a['package_id'] ? ' selected' : '') . '>' . e($p['name']) . '</option>';
              }
          }
        ?>
        <?= $act('package', 'Change package', 'ghost', '<select name="package_id">' . $opts . '</select>') ?>
        <?= $act('password', 'Reset password', 'ghost', '<input name="password" placeholder="new (blank = random)" style="width:170px">') ?>
      </div>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>

  <?php if ($canMoney): ?>
  <details><summary>Add an account</summary>
    <form method="post" action="/subscribers/<?= (int) $sub['id'] ?>/accounts" class="grid g3" style="margin-top:12px">
      <?= csrf_field() ?>
      <div><label>Package</label><select name="package_id" required>
        <?php foreach ($packages as $p): ?><option value="<?= (int) $p['id'] ?>"><?= e(strtoupper($p['service_type']) . ' · ' . $p['name'] . ' · ' . kes($p['price_kes'])) ?></option><?php endforeach; ?>
      </select></div>
      <div><label>Username</label><input name="username" placeholder="default: account no"></div>
      <div><label>Password</label><input name="password" placeholder="blank = random"></div>
      <div><label>Router</label><select name="router_id"><option value="">Any router</option>
        <?php foreach ($routers as $ro): ?><option value="<?= (int) $ro['id'] ?>"><?= e($ro['name']) ?></option><?php endforeach; ?></select></div>
      <div><label>Static IP</label><input name="static_ip"></div>
      <div><label>&nbsp;</label><button class="btn">Add account</button></div>
    </form>
  </details>
  <?php endif; ?>
</div>

<?php if ($canMoney): ?>
<div class="grid g2">
  <div class="card">
    <h2>Record cash payment</h2>
    <form method="post" action="/subscribers/<?= (int) $sub['id'] ?>/payment" class="inline">
      <?= csrf_field() ?>
      <input type="number" name="amount" min="1" placeholder="Amount (KES)" required style="width:150px">
      <input name="reference" placeholder="Receipt / note (optional)" style="flex:1">
      <button class="btn">Record</button>
    </form>
    <p class="hint">Credits the wallet and renews any lapsed account the balance covers.</p>
  </div>
  <div class="card">
    <h2>Send M-Pesa prompt</h2>
    <?php if ($accounts): ?>
    <form method="post" action="/subscribers/<?= (int) $sub['id'] ?>/stk" class="inline">
      <?= csrf_field() ?>
      <select name="account_id"><?php foreach ($accounts as $a): ?><option value="<?= (int) $a['id'] ?>"><?= e($a['username'] . ' · ' . kes($a['price_kes'])) ?></option><?php endforeach; ?></select>
      <input name="phone" value="<?= e($sub['phone'] ?? '') ?>" placeholder="07..." style="width:150px">
      <button class="btn">Send STK push</button>
    </form>
    <?php else: ?><p class="muted">Add an account first.</p><?php endif; ?>
  </div>
</div>
<?php endif; ?>

<div class="grid g2">
  <div class="card">
    <h2>Wallet ledger</h2>
    <?php if (!$ledger): ?><p class="muted">No transactions.</p><?php else: ?>
    <table><tr><th>When</th><th>What</th><th class="num">Amount</th><th class="num">Balance</th></tr>
      <?php foreach ($ledger as $l): ?>
        <tr><td><?= fmt_dt($l['created_at']) ?></td><td><?= e($l['kind']) ?> <span class="muted"><?= e($l['note'] ?? '') ?></span></td>
          <td class="num" style="color:<?= $l['amount_kes'] < 0 ? 'var(--bad)' : 'var(--good)' ?>"><?= ($l['amount_kes'] > 0 ? '+' : '') . number_format((int) $l['amount_kes']) ?></td>
          <td class="num"><?= number_format((int) $l['balance_after']) ?></td></tr>
      <?php endforeach; ?></table>
    <?php endif; ?>
  </div>
  <div class="card">
    <h2>Recent sessions</h2>
    <?php if (!$usage): ?><p class="muted">No sessions recorded yet.</p><?php else: ?>
    <table><tr><th>Start</th><th>IP / MAC</th><th class="num">Down / Up</th></tr>
      <?php foreach ($usage as $u): ?>
        <tr><td><?= fmt_dt($u['acctstarttime']) ?><?= $u['acctstoptime'] ? '' : ' <span class="badge b-online">live</span>' ?></td>
          <td><?= e($u['ip'] ?? '') ?><br><span class="muted"><?= e($u['callingstationid'] ?? '') ?></span></td>
          <td class="num"><?= fmt_bytes($u['acctoutputoctets']) ?> / <?= fmt_bytes($u['acctinputoctets']) ?></td></tr>
      <?php endforeach; ?></table>
    <?php endif; ?>
  </div>
</div>

<?php if ($canMoney): ?>
<div class="card">
  <details><summary>Edit customer details</summary>
    <form method="post" action="/subscribers/<?= (int) $sub['id'] ?>/edit" class="grid g2" style="margin-top:12px">
      <?= csrf_field() ?>
      <div><label>Name</label><input name="name" value="<?= e($sub['name']) ?>"></div>
      <div><label>Phone</label><input name="phone" value="<?= e($sub['phone'] ?? '') ?>"></div>
      <div><label>Email</label><input name="email" value="<?= e($sub['email'] ?? '') ?>"></div>
      <div><label>Location</label><input name="location" value="<?= e($sub['location'] ?? '') ?>"></div>
      <div><button class="btn">Save</button></div>
    </form>
  </details>
</div>
<?php endif; ?>
