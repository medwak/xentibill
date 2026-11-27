<div class="topbar"><div><h1>Payments</h1><p class="sub">M-Pesa (STK and Paybill/Till) and cash</p></div></div>

<form class="inline card" method="get" action="/payments">
  <input name="q" value="<?= e($q) ?>" placeholder="Receipt, phone, account or name" style="flex:1;min-width:220px">
  <select name="status">
    <option value="">All</option>
    <?php foreach (['applied', 'pending', 'unmatched', 'failed'] as $s): ?>
      <option value="<?= $s ?>" <?= $status === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
    <?php endforeach; ?>
  </select>
  <button class="btn ghost">Filter</button>
</form>

<?php if ($status === 'unmatched'): ?>
  <div class="flash error">These M-Pesa payments did not match any account number or phone. Assign each one to the right subscriber; it is credited immediately.</div>
<?php endif; ?>

<div class="card">
  <?php if (!$rows): ?><p class="muted">No payments.</p><?php else: ?>
  <table>
    <tr><th>When</th><th>Method</th><th>Receipt</th><th>Phone</th><th>Account ref</th><th>Subscriber</th><th>Status</th><th class="num">Amount</th></tr>
    <?php foreach ($rows as $p): ?>
      <tr>
        <td><?= fmt_dt($p['created_at']) ?></td>
        <td><?= e(str_replace('_', ' ', $p['provider'])) ?></td>
        <td><code><?= e($p['provider_ref'] ?? '') ?></code></td>
        <td><?= e($p['phone'] ?? '') ?></td>
        <td><?= e($p['account_ref'] ?? '') ?></td>
        <td>
          <?php if ($p['subscriber_id']): ?>
            <a href="/subscribers/<?= (int) $p['subscriber_id'] ?>"><?= e($p['subscriber_name']) ?></a>
          <?php elseif ($p['status'] === 'unmatched'): ?>
            <form method="post" action="/payments/<?= (int) $p['id'] ?>/assign" class="inline">
              <?= csrf_field() ?>
              <select name="subscriber_id" required style="max-width:200px">
                <option value="">Choose…</option>
                <?php foreach ($subscribers as $s): ?><option value="<?= (int) $s['id'] ?>"><?= e($s['account_no'] . ' · ' . $s['name']) ?></option><?php endforeach; ?>
              </select>
              <button class="btn sm">Assign</button>
            </form>
          <?php elseif ($p['hotspot_purchase_id']): ?>
            <span class="muted">Hotspot</span>
          <?php endif; ?>
        </td>
        <td><span class="badge b-<?= e($p['status']) ?>" title="<?= e($p['failure_reason'] ?? '') ?>"><?= e($p['status']) ?></span></td>
        <td class="num"><?= kes($p['amount_kes']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>
