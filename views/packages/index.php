<?php use Xentibill\Core\Auth; ?>
<div class="topbar"><div><h1>Packages</h1><p class="sub">Speed, validity and price. Changes apply when users next connect.</p></div>
  <?php if (Auth::can('owner', 'admin')): ?><a class="btn" href="/packages/create">New package</a><?php endif; ?></div>
<div class="card">
  <table>
    <tr><th>Name</th><th>Type</th><th>Speed (down / up)</th><th>Validity</th><th>Data cap</th><th>Devices</th><th class="num">Price</th><th class="num">Active users</th><th></th></tr>
    <?php foreach ($rows as $p): ?>
      <tr style="<?= $p['active'] ? '' : 'opacity:.5' ?>">
        <td><strong><?= e($p['name']) ?></strong><?= $p['active'] ? '' : ' <span class="badge">hidden</span>' ?></td>
        <td><?= e(strtoupper($p['service_type'])) ?></td>
        <td><?= fmt_speed((int) $p['rate_down_kbps']) ?> / <?= fmt_speed((int) $p['rate_up_kbps']) ?></td>
        <td><?= fmt_minutes((int) $p['validity_minutes']) ?></td>
        <td><?= $p['data_cap_mb'] ? round($p['data_cap_mb'] / 1024, 1) . ' GB → ' . fmt_speed((int) $p['fup_down_kbps']) : '—' ?></td>
        <td><?= (int) $p['device_limit'] ?></td>
        <td class="num"><?= kes($p['price_kes']) ?></td>
        <td class="num"><?= (int) $p['active_users'] ?></td>
        <td class="right"><?php if (Auth::can('owner', 'admin')): ?><a href="/packages/<?= (int) $p['id'] ?>/edit">Edit</a><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
