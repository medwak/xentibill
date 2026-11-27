<h1>Add a MikroTik router</h1>
<p class="sub">Requires RouterOS v7 (WireGuard). Start from a router that already has internet on its WAN port.</p>
<?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<form method="post" action="/routers/create" class="card" style="max-width:720px">
  <?= csrf_field() ?>
  <div class="field"><label>Name</label><input name="name" value="<?= e($old['name'] ?? '') ?>" placeholder="e.g. Kahawa tower" required></div>
  <div class="field"><label>Services</label>
    <select name="services">
      <?php foreach (['pppoe,hotspot' => 'PPPoE and Hotspot', 'pppoe' => 'PPPoE only', 'hotspot' => 'Hotspot only'] as $v => $l): ?>
        <option value="<?= $v ?>" <?= ($old['services'] ?? '') === $v ? 'selected' : '' ?>><?= $l ?></option>
      <?php endforeach; ?>
    </select></div>
  <div class="grid g2">
    <div class="field"><label>PPPoE interface</label><input name="pppoe_interface" value="<?= e($old['pppoe_interface'] ?? 'bridge') ?>">
      <div class="hint">Bridge or port facing your customers.</div></div>
    <div class="field"><label>Hotspot interface</label><input name="hotspot_interface" value="<?= e($old['hotspot_interface'] ?? 'bridge') ?>"></div>
    <div class="field"><label>PPPoE client network</label><input name="pppoe_network" value="<?= e($old['pppoe_network'] ?? '10.10.0.0/20') ?>"></div>
    <div class="field"><label>Hotspot client network</label><input name="hotspot_network" value="<?= e($old['hotspot_network'] ?? '10.5.0.0/22') ?>"></div>
  </div>
  <button class="btn">Add router</button>
</form>
