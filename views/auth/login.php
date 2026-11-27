<div class="auth">
  <h1 style="text-align:center;margin-bottom:18px">XentiBill</h1>
  <div class="card">
    <h2>Sign in</h2>
    <?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="/login">
      <?= csrf_field() ?>
      <div class="field"><label>Email</label><input type="email" name="email" value="<?= e($email) ?>" required autofocus></div>
      <div class="field"><label>Password</label><input type="password" name="password" required></div>
      <button class="btn" style="width:100%">Sign in</button>
    </form>
  </div>
  <p class="muted" style="text-align:center">New ISP? <a href="/register">Create an account</a></p>
</div>
