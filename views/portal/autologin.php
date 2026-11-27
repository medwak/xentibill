<div class="card" style="text-align:center">
  <h1>You're connected</h1>
  <p>Signing you in to <?= e($tenant['name']) ?> WiFi…</p>
  <?php if ($expires): ?><p class="muted">Valid until <?= fmt_dt($expires) ?></p><?php endif; ?>
  <p>Your login code: <code style="font-size:18px"><?= e($username) ?></code></p>
  <form id="login" method="post" action="<?= e($action) ?>">
    <input type="hidden" name="username" value="<?= e($username) ?>">
    <input type="hidden" name="password" value="<?= e($password) ?>">
    <?php if ($dst !== ''): ?><input type="hidden" name="dst" value="<?= e($dst) ?>"><?php endif; ?>
    <button class="btn" style="width:100%">Continue</button>
  </form>
</div>
<script>setTimeout(function () { document.getElementById('login').submit(); }, 800);</script>
