<?php $title = 'Dashboard'; $max = max(1, max(array_column($daily, 'total') ?: [1])); ?>
<div class="topbar"><div><h1>Dashboard</h1><p class="sub">Today at a glance</p></div>
  <a class="btn" href="/subscribers/create">Add subscriber</a></div>

<div class="grid g4" style="margin-bottom:18px">
  <div class="stat"><div class="l">Revenue today</div><div class="v"><?= kes($stats['revenue_today']) ?></div></div>
  <div class="stat"><div class="l">Revenue this month</div><div class="v"><?= kes($stats['revenue_month']) ?></div></div>
  <div class="stat"><div class="l">Online now</div><div class="v"><?= (int) $stats['online'] ?></div></div>
  <div class="stat"><div class="l">Routers online</div><div class="v"><?= (int) $stats['routers_online'] ?> / <?= (int) $stats['routers'] ?></div></div>
  <div class="stat"><div class="l">Active accounts</div><div class="v"><?= (int) $stats['active_accounts'] ?></div></div>
  <div class="stat"><div class="l">Expiring in 3 days</div><div class="v"><?= (int) $stats['expiring_soon'] ?></div></div>
  <div class="stat"><div class="l">Expired accounts</div><div class="v"><?= (int) $stats['expired_accounts'] ?></div></div>
  <div class="stat"><div class="l">Unmatched payments</div><div class="v"><a href="/payments?status=unmatched"><?= (int) $stats['unmatched'] ?></a></div></div>
</div>

<div class="card">
  <h2>Revenue, last 14 days</h2>
  <div class="bars">
    <?php foreach ($daily as $d): ?>
      <div title="<?= e($d['day'] . ': ' . kes($d['total'])) ?>" style="height:<?= round($d['total'] / $max * 100) ?>%"></div>
    <?php endforeach; ?>
  </div>
  <div class="bars-x"><?php foreach ($daily as $i => $d): ?><span><?= $i % 2 === 0 ? e($d['day']) : '' ?></span><?php endforeach; ?></div>
</div>

<div class="card">
  <h2>Latest payments</h2>
  <?php if (!$recent): ?><p class="muted">No payments yet.</p><?php else: ?>
  <table>
    <tr><th>When</th><th>From</th><th>Reference</th><th>Status</th><th class="num">Amount</th></tr>
    <?php foreach ($recent as $p): ?>
      <tr>
        <td><?= fmt_dt($p['created_at']) ?></td>
        <td><?= $p['subscriber_id'] ? '<a href="/subscribers/' . (int) $p['subscriber_id'] . '">' . e($p['subscriber_name']) . '</a>' : e($p['phone'] ?: '—') ?></td>
        <td><code><?= e($p['provider_ref'] ?? '') ?></code> <?= e($p['account_ref'] ?? '') ?></td>
        <td><span class="badge b-<?= e($p['status']) ?>"><?= e($p['status']) ?></span></td>
        <td class="num"><?= kes($p['amount_kes']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>
