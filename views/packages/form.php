<?php
$isEdit = !empty($pkg['id']);
$mins = (int) ($pkg['validity_minutes'] ?? 0);
if (isset($pkg['validity'])) {
    $val = $pkg['validity'];
    $unit = $pkg['validity_unit'] ?? 'days';
} elseif ($mins && $mins % 43200 === 0) {
    [$val, $unit] = [$mins / 43200, 'months'];
} elseif ($mins && $mins % 1440 === 0) {
    [$val, $unit] = [$mins / 1440, 'days'];
} elseif ($mins && $mins % 60 === 0) {
    [$val, $unit] = [$mins / 60, 'hours'];
} else {
    [$val, $unit] = [$mins ?: '', 'minutes'];
}
$mbps = static fn ($kbpsKey, $mbpsKey) => $pkg[$mbpsKey] ?? (isset($pkg[$kbpsKey]) && $pkg[$kbpsKey] ? round($pkg[$kbpsKey] / 1024, 2) : '');
?>
<h1><?= $isEdit ? 'Edit package' : 'New package' ?></h1>
<p class="sub">Speeds are sent to MikroTik as <code>Mikrotik-Rate-Limit</code> through RADIUS.</p>
<?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<form method="post" action="<?= $isEdit ? '/packages/' . (int) $pkg['id'] . '/edit' : '/packages/create' ?>" class="card" style="max-width:720px">
  <?= csrf_field() ?>
  <div class="grid g2">
    <div class="field"><label>Name</label><input name="name" value="<?= e($pkg['name'] ?? '') ?>" required placeholder="e.g. Home 10 Mbps"></div>
    <div class="field"><label>Service</label>
      <select name="service_type" <?= $isEdit ? 'disabled' : '' ?>>
        <option value="hotspot" <?= ($pkg['service_type'] ?? '') === 'hotspot' ? 'selected' : '' ?>>Hotspot (pay per session / voucher)</option>
        <option value="pppoe" <?= ($pkg['service_type'] ?? '') === 'pppoe' ? 'selected' : '' ?>>PPPoE (home broadband)</option>
      </select></div>
    <div class="field"><label>Price (KES)</label><input type="number" min="0" name="price_kes" value="<?= e($pkg['price_kes'] ?? '') ?>" required></div>
    <div class="field"><label>Validity</label>
      <div class="inline"><input type="number" min="1" name="validity" value="<?= e($val) ?>" required style="width:100px">
        <select name="validity_unit"><?php foreach (['minutes', 'hours', 'days', 'months'] as $u): ?><option <?= $unit === $u ? 'selected' : '' ?>><?= $u ?></option><?php endforeach; ?></select></div>
      <div class="hint">1 month = 30 days.</div></div>
    <div class="field"><label>Download speed (Mbps)</label><input type="number" step="0.01" min="0.01" name="rate_down_mbps" value="<?= e($mbps('rate_down_kbps', 'rate_down_mbps')) ?>" required></div>
    <div class="field"><label>Upload speed (Mbps)</label><input type="number" step="0.01" min="0.01" name="rate_up_mbps" value="<?= e($mbps('rate_up_kbps', 'rate_up_mbps')) ?>" required></div>
    <div class="field"><label>Devices at once</label><input type="number" min="1" name="device_limit" value="<?= e($pkg['device_limit'] ?? 1) ?>"></div>
    <div class="field"><label>Sort order</label><input type="number" name="sort" value="<?= e($pkg['sort'] ?? 0) ?>"></div>
  </div>
  <details><summary>Fair usage policy and IP pool</summary>
    <div class="grid g3" style="margin-top:12px">
      <div class="field"><label>Data cap (GB per period)</label><input type="number" step="0.1" min="0" name="data_cap_gb" value="<?= e($pkg['data_cap_gb'] ?? (!empty($pkg['data_cap_mb']) ? round($pkg['data_cap_mb'] / 1024, 1) : '')) ?>"></div>
      <div class="field"><label>FUP download (Mbps)</label><input type="number" step="0.01" min="0" name="fup_down_mbps" value="<?= e($mbps('fup_down_kbps', 'fup_down_mbps')) ?>"></div>
      <div class="field"><label>FUP upload (Mbps)</label><input type="number" step="0.01" min="0" name="fup_up_mbps" value="<?= e($mbps('fup_up_kbps', 'fup_up_mbps')) ?>"></div>
    </div>
    <div class="field"><label>MikroTik IP pool name</label><input name="ip_pool" value="<?= e($pkg['ip_pool'] ?? '') ?>" placeholder="Leave blank to use the router default">
      <div class="hint">Sent as Framed-Pool. The pool must exist on the router.</div></div>
  </details>
  <div class="field" style="margin-top:12px"><label class="inline"><input type="checkbox" name="active" value="1" <?= !empty($pkg['active']) && $pkg['active'] !== 'f' ? 'checked' : '' ?> style="width:auto"> Available for sale</label></div>
  <button class="btn"><?= $isEdit ? 'Save package' : 'Create package' ?></button>
  <a href="/packages" class="btn ghost">Cancel</a>
</form>
