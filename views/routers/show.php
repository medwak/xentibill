<div class="topbar">
  <div><h1><?= e($router['name']) ?> <span class="badge b-<?= e($router['status']) ?>"><?= e($router['status']) ?></span></h1>
    <p class="sub">VPN IP <code><?= e($router['ip']) ?></code> · <?= e(str_replace(',', ' + ', strtoupper($router['services']))) ?> · last seen <?= fmt_dt($router['last_seen_at']) ?></p></div>
  <a class="btn ghost" href="/routers/<?= (int) $router['id'] ?>/script">Download .rsc</a>
</div>

<?php if ($health): ?>
<div class="grid g4" style="margin-bottom:18px">
  <div class="stat"><div class="l">CPU load</div><div class="v"><?= e($health['cpu_load'] ?? '—') ?>%</div></div>
  <div class="stat"><div class="l">Free memory</div><div class="v"><?= fmt_bytes($health['free_memory'] ?? 0) ?></div></div>
  <div class="stat"><div class="l">Uptime</div><div class="v" style="font-size:18px"><?= e($health['uptime'] ?? '—') ?></div></div>
  <div class="stat"><div class="l">Active sessions</div><div class="v"><?= (int) ($health['active_sessions'] ?? 0) ?></div></div>
</div>
<?php endif; ?>

<div class="card">
  <h2>1. Link the router</h2>
  <p>Open <strong>Winbox → New Terminal</strong> (or SSH) and paste this one line. It downloads and runs the full setup:</p>
  <pre><?= e($oneLiner) ?></pre>
  <p class="hint">Re-running it is safe; it replaces its own previous settings. The router shows as online once the VPN connects and the first health check succeeds.</p>
  <details><summary>Show the full script</summary><pre><?= e($script) ?></pre></details>
</div>

<?php if (str_contains($router['services'], 'hotspot')): ?>
<div class="card">
  <h2>2. Hotspot captive portal</h2>
  <p>Customers on the hotspot are redirected to:</p>
  <pre><?= e($portalUrl) ?></pre>
  <p class="hint">The script installs a <code>login.html</code> on the router that sends guests to this page with their MAC and IP.</p>
</div>
<?php endif; ?>

<div class="card">
  <h2>Online on this router (<?= count($sessions) ?>)</h2>
  <?php if (!$sessions): ?><p class="muted">Nobody online.</p><?php else: ?>
  <table><tr><th>User</th><th>IP</th><th>MAC</th><th>Since</th><th class="num">Down / Up</th></tr>
    <?php foreach ($sessions as $s): ?>
      <tr><td><?= e($s['username']) ?></td><td><?= e($s['ip'] ?? '') ?></td><td><?= e($s['callingstationid'] ?? '') ?></td><td><?= fmt_dt($s['acctstarttime']) ?></td>
        <td class="num"><?= fmt_bytes($s['acctoutputoctets']) ?> / <?= fmt_bytes($s['acctinputoctets']) ?></td></tr>
    <?php endforeach; ?></table>
  <?php endif; ?>
</div>
