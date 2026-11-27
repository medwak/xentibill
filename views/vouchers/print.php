<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Vouchers</title>
<style>
  body { font-family: system-ui, sans-serif; margin: 10mm; }
  .sheet { display: grid; grid-template-columns: repeat(4, 1fr); gap: 4mm; }
  .v { border: 1px dashed #555; border-radius: 6px; padding: 4mm; text-align: center; break-inside: avoid; }
  .v .t { font-size: 11px; color: #444; }
  .v .c { font-family: ui-monospace, monospace; font-size: 20px; font-weight: 700; letter-spacing: 2px; margin: 2mm 0; }
  .v .p { font-size: 12px; }
  .no-print { margin-bottom: 6mm; }
  @media print { .no-print { display: none; } body { margin: 6mm; } }
</style></head>
<body>
<div class="no-print"><button onclick="window.print()">Print</button> <?= count($rows) ?> unused vouchers</div>
<div class="sheet">
<?php foreach ($rows as $v): ?>
  <div class="v">
    <div class="t"><?= e($tenant) ?> WiFi</div>
    <div class="c"><?= e($v['code']) ?></div>
    <div class="p"><?= e($v['name']) ?> · <?= kes($v['price_kes']) ?></div>
    <div class="t">Connect to WiFi, enter the code. Valid <?= e(fmt_minutes((int) $v['validity_minutes'])) ?> from first use.</div>
  </div>
<?php endforeach; ?>
</div>
</body></html>
