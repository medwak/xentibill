<h1><?= e($tenant['name']) ?></h1>
<?php if ($payment === null): ?>
<p class="sub" style="text-align:center">Pay for your home internet with M-Pesa</p>
<form method="post" action="/pay/<?= e(rawurlencode($tenant['slug'])) ?>" class="card">
  <?= csrf_field() ?>
  <div class="field"><label>Account number</label><input name="account" placeholder="e.g. XB1001" autocapitalize="characters" required></div>
  <div class="field"><label>M-Pesa number</label><input name="phone" inputmode="tel" placeholder="0712 345 678" required></div>
  <button class="btn" style="width:100%;padding:12px">Send M-Pesa prompt</button>
  <p class="hint">You can also pay via Paybill using your account number as the account.</p>
</form>
<?php else: ?>
<div class="card" style="text-align:center">
  <?php if ($payment['status'] === 'applied'): ?>
    <h2>Payment received</h2>
    <p><?= kes($payment['amount_kes']) ?> received. <?= $payment['expires_at'] ? 'Your internet is active until <strong>' . fmt_dt($payment['expires_at']) . '</strong>.' : '' ?></p>
    <p class="muted">If you are not reconnected within a minute, restart your router.</p>
  <?php elseif ($payment['status'] === 'failed'): ?>
    <h2>Payment not completed</h2>
    <p class="muted"><?= e($payment['failure_reason'] ?? '') ?></p>
    <a class="btn" href="/pay/<?= e(rawurlencode($tenant['slug'])) ?>">Try again</a>
  <?php else: ?>
    <h2>Check your phone</h2>
    <p>Enter your M-Pesa PIN to pay <?= kes($payment['amount_kes']) ?>.</p>
    <div class="spinner"></div>
    <script>
      (function poll(n){ fetch(<?= json_encode($statusUrl) ?>, {headers:{Accept:'application/json'},cache:'no-store'}).then(r=>r.json()).then(d=>{
        if (d.status !== 'pending' && d.status !== 'confirmed') location.reload(); else if (n < 100) setTimeout(()=>poll(n+1), 3000);
      }).catch(()=>setTimeout(()=>poll(n+1), 4000)); })(0);
    </script>
  <?php endif; ?>
</div>
<?php endif; ?>
