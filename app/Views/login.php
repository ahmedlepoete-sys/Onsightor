<?php if (!empty($step2)): ?>
<form method="post" action="index.php?p=login" class="card auth">
  <div class="brand dark"><span class="logo"></span><?= h(app_name()) ?></div>
  <h1>Two-factor code</h1>
  <p class="sub">Enter the 6-digit code from your authenticator app, or one of your recovery codes.</p>
  <?php if ($error): ?><div class="flash err"><?= h($error) ?></div><?php endif; ?>
  <?= Auth::csrfField() ?>
  <label>Code<input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="11" required autofocus></label>
  <button class="btn primary" type="submit">Verify</button>
  <a class="sub" href="index.php?p=login&amp;restart=1">← Use a different account</a>
</form>
<?php else: ?>
<form method="post" action="index.php?p=login" class="card auth">
  <div class="brand dark"><span class="logo"></span><?= h(app_name()) ?></div>
  <h1>Sign in</h1>
  <?php if ($error): ?><div class="flash err"><?= h($error) ?></div><?php endif; ?>
  <?= Auth::csrfField() ?>
  <label>Username<input name="username" autocomplete="username" required autofocus></label>
  <label>Password<input type="password" name="password" autocomplete="current-password" required></label>
  <button class="btn primary" type="submit">Sign in</button>
</form>
<?php endif; ?>
