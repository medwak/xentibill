<div class="topbar"><div><h1>Vouchers</h1><p class="sub">Prepaid hotspot codes. Time starts at the first login.</p></div></div>

<div class="grid g2">
  <form method="post" action="/vouchers" class="card">
    <?= csrf_field() ?>
    <h2>Generate a batch</h2>
    <div class="field"><label>Package</label><select name="package_id" required>
      <?php foreach ($packages as $p): ?><option value="<?= (int) $p['id'] ?>"><?= e($p['name'] . ' · ' . kes($p['price_kes'])) ?></option><?php endforeach; ?>
    </select></div>
    <div class="grid g3">
      <div class="field"><label>Quantity</label><input type="number" name="quantity" min="1" max="1000" value="50"></div>
      <div class="field"><label>Prefix</label><input name="prefix" maxlength="4" placeholder="optional"></div>
      <div class="field"><label>Code length</label><input type="number" name="length" min="5" max="10" value="6"></div>
    </div>
    <div class="field"><label>Note</label><input name="note" placeholder="e.g. Reseller: Mama Njeri shop"></div>
    <button class="btn">Generate</button>
  </form>
  <div class="card">
    <h2>Look up a code</h2>
    <form method="get" action="/vouchers" class="inline"><input name="code" placeholder="Voucher code" style="flex:1"><button class="btn ghost">Find</button></form>
    <?php if ($lookup === false): ?><p class="flash error" style="margin-top:12px">No such code.</p>
    <?php elseif ($lookup): ?>
      <table style="margin-top:12px">
        <tr><td>Code</td><td><code><?= e($lookup['code']) ?></code></td></tr>
        <tr><td>Package</td><td><?= e($lookup['package_name']) ?></td></tr>
        <tr><td>Status</td><td><span class="badge b-<?= e($lookup['status']) ?>"><?= e($lookup['status']) ?></span></td></tr>
        <tr><td>First used</td><td><?= fmt_dt($lookup['first_used_at']) ?></td></tr>
        <tr><td>Expires</td><td><?= fmt_dt($lookup['expires_at']) ?></td></tr>
      </table>
    <?php endif; ?>
  </div>
</div>

<div class="card">
  <h2>Batches</h2>
  <?php if (!$batches): ?><p class="muted">No vouchers yet.</p><?php else: ?>
  <table>
    <tr><th>#</th><th>Created</th><th>Package</th><th>Note</th><th class="num">Unused</th><th class="num">In use</th><th class="num">Used up</th><th></th></tr>
    <?php foreach ($batches as $b): ?>
      <tr><td><?= (int) $b['id'] ?></td><td><?= fmt_dt($b['created_at']) ?></td><td><?= e($b['package_name']) ?> (<?= kes($b['price_kes']) ?>)</td><td><?= e($b['note'] ?? '') ?></td>
        <td class="num"><?= (int) $b['unused'] ?></td><td class="num"><?= (int) $b['active'] ?></td><td class="num"><?= (int) $b['expired'] ?></td>
        <td class="right"><a href="/vouchers/batch/<?= (int) $b['id'] ?>/print" target="_blank">Print</a> · <a href="/vouchers/batch/<?= (int) $b['id'] ?>/csv">CSV</a></td></tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>
