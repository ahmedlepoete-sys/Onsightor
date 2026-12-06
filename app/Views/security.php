<?php /** @var array $me @var array $checks @var ?string $setup @var ?array $recovery @var int $codesLeft @var ?int $prevLogin */ ?>
<div class="top"><div><h1>Security</h1>
  <span class="sub"><?= $prevLogin ? 'Previous sign-in: ' . h(date('j M Y, H:i', $prevLogin)) : 'First sign-in on record' ?></span></div></div>

<section class="card pad">
  <h2>Security check</h2>
  <ul class="checks big">
    <?php foreach ($checks as [$label, $status, $detail]): ?>
      <li><span class="dot <?= $status ?>"><?= $status === 'ok' ? '✓' : ($status === 'warn' ? '!' : '✗') ?></span>
        <div><strong><?= h($label) ?></strong><br><span class="sub"><?= h($detail) ?></span></div></li>
    <?php endforeach; ?>
  </ul>
  <?php if (is_file(APP_ROOT . '/public/install.php')): ?>
  <form method="post" action="index.php?p=security" class="inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="delete_installer">
    <button class="btn sm" type="submit">Delete install.php now</button></form>
  <?php endif; ?>
</section>

<section class="card pad form" id="session">
  <h2>Stay signed in</h2>
  <p class="sub">How long a sign-in lasts on a browser before you are asked for your password again. Installing updates and changing two-factor settings still ask for your password.</p>
  <form method="post" action="index.php?p=security" class="form-inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="session">
    <label for="session_months" class="sr-only">Stay signed in for</label>
    <select name="session_months" id="session_months">
      <?php $curM = intdiv(Auth::sessionSeconds(), 30 * 86400); foreach (Auth::SESSION_MONTHS as $m): ?>
        <option value="<?= $m ?>"<?= $m === $curM ? ' selected' : '' ?>><?= $m ?> month<?= $m === 1 ? '' : 's' ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn primary" type="submit">Save</button>
  </form>
  <form method="post" action="index.php?p=security" class="inline" data-confirm="Sign out every other browser and phone?"><?= Auth::csrfField() ?><input type="hidden" name="action" value="signout_others">
    <button class="btn sm" type="submit">Sign out all other browsers</button>
    <span class="sub">Use this if you signed in on a computer that isn't yours.</span></form>
</section>

<form method="post" action="index.php?p=security" class="card pad form" id="lockout">
  <h2>Sign-in protection</h2>
  <p class="sub">Wrong passwords and wrong two-factor codes both count. A successful sign-in resets the count.<?= Alerts::configured() ? ' You get a Telegram message when a block starts.' : '' ?></p>
  <?= Auth::csrfField() ?><input type="hidden" name="action" value="lockout">
  <div class="row">
    <label>Failed attempts allowed<input type="number" name="login_max_attempts" min="<?= Auth::LOCK_ATTEMPTS[0] ?>" max="<?= Auth::LOCK_ATTEMPTS[1] ?>" value="<?= Auth::lockAttempts() ?>" required></label>
    <label>Then block for (minutes)<input type="number" name="login_lock_minutes" min="<?= Auth::LOCK_MINUTES[0] ?>" max="<?= Auth::LOCK_MINUTES[1] ?>" value="<?= Auth::lockMinutes() ?>" required></label>
  </div>
  <button class="btn primary" type="submit">Save</button>
</form>

<form method="post" action="index.php?p=security" class="card pad form" id="password">
  <h2>Change password</h2>
  <?= Auth::csrfField() ?><input type="hidden" name="action" value="password">
  <div class="row">
    <label>Current password<input type="password" name="current_password" autocomplete="current-password" required></label>
    <label>New password (10+ characters)<input type="password" name="new_password" minlength="10" autocomplete="new-password" required></label>
    <label>Repeat new password<input type="password" name="new_password2" minlength="10" autocomplete="new-password" required></label>
  </div>
  <button class="btn primary" type="submit">Change password</button>
</form>

<section class="card pad" id="twofa">
  <h2>Two-factor sign-in</h2>
  <?php if ($recovery): ?>
    <div class="flash warn"><strong>Your recovery codes — save them now, they are shown only once.</strong><br>
      Each works one time if you lose your phone.
      <div class="code"><pre id="rc"><?= h(implode("\n", $recovery)) ?></pre><button class="btn sm" data-copy="rc">Copy</button></div></div>
  <?php endif; ?>

  <?php if (!empty($me['totp_secret'])): ?>
    <p class="status ok">On — signing in needs your password and a code from your authenticator app.</p>
    <p class="sub"><?= $codesLeft ?> recovery code<?= $codesLeft === 1 ? '' : 's' ?> left.</p>
    <div class="btns">
      <form method="post" action="index.php?p=security" class="form-inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="recovery_new">
        <input type="password" name="password" placeholder="Your password" autocomplete="current-password" required>
        <button class="btn" type="submit">New recovery codes</button></form>
      <form method="post" action="index.php?p=security" class="form-inline" data-confirm="Turn off two-factor sign-in?"><?= Auth::csrfField() ?><input type="hidden" name="action" value="2fa_disable">
        <input type="password" name="password" placeholder="Your password" autocomplete="current-password" required>
        <button class="btn danger" type="submit">Turn off</button></form>
    </div>
  <?php elseif ($setup): ?>
    <ol class="help">
      <li>Open your authenticator app (Google Authenticator, Microsoft Authenticator, Authy, 1Password, Bitwarden…) and choose <em>Add account → Enter a setup key</em>.</li>
      <li>Account name: <code><?= h(app_name()) ?></code> — Key: <div class="code"><pre id="sk"><?= h(trim(chunk_split($setup, 4, ' '))) ?></pre><button class="btn sm" data-copy="sk">Copy</button></div>
        Type: time-based, 6 digits. <span class="sub">Some apps also accept this link: <code class="wrap"><?= h(Totp::uri($setup, (string)$me['username'], app_name())) ?></code></span></li>
      <li>Enter the 6-digit code the app shows:</li>
    </ol>
    <div class="btns">
      <form method="post" action="index.php?p=security" class="form-inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="2fa_confirm">
        <input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="123456" required autofocus>
        <button class="btn primary" type="submit">Turn on</button></form>
      <form method="post" action="index.php?p=security" class="inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="2fa_cancel"><button class="btn" type="submit">Cancel</button></form>
    </div>
  <?php else: ?>
    <p class="status warn">Off. Turn it on so a stolen password alone can't open your dashboard.</p>
    <form method="post" action="index.php?p=security" class="form-inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="2fa_start">
      <input type="password" name="password" placeholder="Your password" autocomplete="current-password" required>
      <button class="btn primary" type="submit">Set up two-factor sign-in</button></form>
  <?php endif; ?>
</section>

<section class="card pad">
  <h2>Built-in protections</h2>
  <ul class="help">
    <li>Sign-in locked for 15 minutes after 5 wrong passwords or codes (per IP); failed attempts are logged.</li>
    <li>Sessions expire after 2 hours idle / 12 hours total. Changing your password signs out every other browser.</li>
    <li>Session cookie: HttpOnly, SameSite=Strict, Secure + <code>__Host-</code> prefix on HTTPS. HSTS on HTTPS.</li>
    <li>Strict Content-Security-Policy, no framing, CSRF token on every form, all output escaped, prepared SQL only.</li>
    <li>Your password is asked again before installing updates, rolling back, or changing two-factor settings.</li>
    <li>PHP errors are never shown to visitors (logged in <code>storage/logs/</code>).</li>
  </ul>
</section>
