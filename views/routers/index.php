<div class="topbar"><div><h1>Routers</h1><p class="sub">MikroTik devices linked over the WireGuard VPN</p></div>
  <a class="btn" href="/routers/create">Add router</a></div>
<div class="card">
  <?php if (!$rows): ?>
    <p>No routers yet. <a href="/routers/create">Add your first MikroTik</a>: you'll get one command to paste into its terminal.</p>
  <?php else: ?>
  <table>
    <tr><th>Name</th><th>Status</th><th>VPN IP</th><th>Services</th><th>Last seen</th><th class="num">Online users</th></tr>
    <?php foreach ($rows as $r): $h = $r['health'] ? json_decode($r['health'], true) : []; ?>
      <tr>
        <td><a href="/routers/<?= (int) $r['id'] ?>"><strong><?= e($r['name']) ?></strong></a><br><span class="muted"><?= e(($h['board'] ?? '') . ' ' . ($h['version'] ?? '')) ?></span></td>
        <td><span class="badge b-<?= e($r['status']) ?>"><?= e($r['status']) ?></span></td>
        <td><code><?= e($r['ip']) ?></code></td>
        <td><?= e(str_replace(',', ' + ', strtoupper($r['services']))) ?></td>
        <td><?= fmt_dt($r['last_seen_at']) ?></td>
        <td class="num"><?= (int) $r['online'] ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>
