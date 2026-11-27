<div class="topbar"><div><h1>Subscribers</h1><p class="sub">Customers and their PPPoE / hotspot accounts</p></div>
  <a class="btn" href="/subscribers/create">Add subscriber</a></div>

<form class="inline card" method="get" action="/subscribers">
  <input name="q" value="<?= e($q) ?>" placeholder="Name, account no, phone or username" style="flex:1;min-width:220px">
  <select name="status">
    <option value="">Any status</option>
    <?php foreach (['active', 'expired', 'suspended'] as $s): ?>
      <option value="<?= $s ?>" <?= $status === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
    <?php endforeach; ?>
  </select>
  <button class="btn ghost">Search</button>
</form>

<div class="card">
  <?php if (!$rows): ?><p class="muted">No subscribers found.</p><?php else: ?>
  <table>
    <tr><th>Account</th><th>Name</th><th>Phone</th><th>Accounts</th><th>Next expiry</th><th class="num">Wallet</th></tr>
    <?php foreach ($rows as $s): ?>
      <tr>
        <td><a href="/subscribers/<?= (int) $s['id'] ?>"><code><?= e($s['account_no']) ?></code></a></td>
        <td><a href="/subscribers/<?= (int) $s['id'] ?>"><?= e($s['name']) ?></a></td>
        <td><?= e($s['phone'] ?? '—') ?></td>
        <td>
          <?php foreach (array_filter(explode(',', (string) $s['accounts'])) as $a): [$u, $st] = explode(':', $a) + [1 => '']; ?>
            <span class="badge b-<?= e($st) ?>"><?= e($u) ?></span>
          <?php endforeach; ?>
        </td>
        <td><?= fmt_dt($s['next_expiry']) ?></td>
        <td class="num"><?= kes($s['balance']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
  <div class="inline" style="margin-top:12px">
    <?php if ($page > 1): ?><a class="btn ghost sm" href="?<?= e(http_build_query(['q' => $q, 'status' => $status, 'page' => $page - 1])) ?>">← Previous</a><?php endif; ?>
    <?php if ($hasMore): ?><a class="btn ghost sm" href="?<?= e(http_build_query(['q' => $q, 'status' => $status, 'page' => $page + 1])) ?>">Next →</a><?php endif; ?>
  </div>
</div>
