<?php use Xentibill\Core\Auth; ?>
<div class="topbar"><div><h1>Online now</h1><p class="sub"><?= count($rows) ?> live sessions from RADIUS accounting (updated every 5 minutes)</p></div></div>
<div class="card">
  <?php if (!$rows): ?><p class="muted">Nobody is online.</p><?php else: ?>
  <table>
    <tr><th>User</th><th>Type</th><th>Router</th><th>IP / MAC</th><th>Since</th><th class="num">Down / Up</th><th></th></tr>
    <?php foreach ($rows as $s): ?>
      <tr>
        <td><?= $s['subscriber_id'] ? '<a href="/subscribers/' . (int) $s['subscriber_id'] . '">' . e($s['username']) . '</a><br><span class="muted">' . e($s['subscriber_name']) . '</span>' : e($s['username']) ?></td>
        <td><?= e($s['kind']) ?></td>
        <td><?= e($s['router_name']) ?></td>
        <td><?= e($s['ip'] ?? '') ?><br><span class="muted"><?= e($s['callingstationid'] ?? '') ?></span></td>
        <td><?= fmt_dt($s['acctstarttime']) ?></td>
        <td class="num"><?= fmt_bytes($s['acctoutputoctets']) ?> / <?= fmt_bytes($s['acctinputoctets']) ?></td>
        <td class="right">
          <?php if (Auth::can('owner', 'admin', 'technician')): ?>
          <form method="post" action="/sessions/disconnect"><?= csrf_field() ?><input type="hidden" name="username" value="<?= e($s['username']) ?>"><button class="btn sm ghost">Kick</button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>
