<div class="auth">
  <h1 style="text-align:center;margin-bottom:18px">XentiBill</h1>
  <div class="card">
    <h2>Create your ISP account</h2>
    <?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="/register">
      <?= csrf_field() ?>
      <div class="field"><label>ISP / business name</label><input name="isp_name" value="<?= e($old['isp_name'] ?? '') ?>" required></div>
      <div class="field"><label>Your name</label><input name="name" value="<?= e($old['name'] ?? '') ?>" required></div>
      <div class="field"><label>Email</label><input type="email" name="email" value="<?= e($old['email'] ?? '') ?>" required></div>
      <div class="field"><label>Phone</label><input name="phone" value="<?= e($old['phone'] ?? '') ?>" placeholder="0712345678"></div>
      <div class="field"><label>Password</label><input type="password" name="password" minlength="8" required></div>
      <button class="btn" style="width:100%">Create account</button>
    </form>
  </div>
  <p class="muted" style="text-align:center">Already have an account? <a href="/login">Sign in</a></p>
</div>
