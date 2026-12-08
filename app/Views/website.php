<?php
/** @var array $w @var ?string $newKey */
$base = rtrim((string)config('app_url'), '/');
$isLocal = $w['domain'] === 'localhost' || str_ends_with($w['domain'], '.localhost') || str_ends_with($w['domain'], '.test');
// data-cfasync / nowprocket / data-no-optimize / data-no-defer / nitro-exclude: speed tools (Cloudflare Rocket Loader,
// WP Rocket, LiteSpeed Cache, NitroPack) leave the tracker alone, so visits are counted on page load.
$snippet = '<script data-cfasync="false" defer nowprocket data-no-optimize="1" data-no-defer="1" nitro-exclude src="' . $base . '/s.js" data-site="' . $w['site_id'] . '" data-api="' . $base . '/c.php"' . ($isLocal ? ' data-local="true"' : '') . '></script>';
$last = (int)($w['last_event_at'] ?? 0);
?>
<div class="top"><div><h1 class="with-ico"><?= View::siteIcon($w, 26) ?><?= h($w['name']) ?></h1><span class="sub mono"><?= h($w['domain']) ?> · Site ID <?= h($w['site_id']) ?></span></div>
  <a class="btn" href="<?= View::url(['p' => 'overview', 'site' => $w['id']]) ?>">View stats →</a></div>

<section class="card pad">
  <h2>1. Tracking code</h2>
  <p>Paste this in the <code>&lt;head&gt;</code> of every page of <?= h($w['domain']) ?>:</p>
  <div class="code"><pre id="snip"><?= h($snippet) ?></pre><button class="btn sm" data-copy="snip">Copy</button></div>
  <p class="sub">After adding it, clear your site's page cache (and Cloudflare's), or visitors keep getting pages without it. On WordPress, the free Onsightor plugin adds it for you and keeps speed plugins from delaying it. <a href="https://onsightor.com/docs#speed-tools" target="_blank" rel="noopener">Speed and cache tools</a></p>
  <p class="status <?= $last ? 'ok' : 'wait' ?>"><?= $last ? 'Receiving data · last hit ' . h(View::ago($last)) : 'Waiting for the first hit — open your site in a browser after installing.' ?></p>
  <details>
    <summary>Options, custom events and exclusions</summary>
    <ul class="help">
      <li>Custom event: <code>Analytics.track('signup')</code> or <code>Analytics.track('purchase', {value: 49, currency: 'USD'})</code></li>
      <li>Calls made before the script loads: add <code>&lt;script&gt;window.Analytics=window.Analytics||{track:function(){(this.q=this.q||[]).push(arguments)}}&lt;/script&gt;</code> above the tag.</li>
      <li>Manual pageview (custom routers): <code>Analytics.pageview()</code>. Single-page apps using the History API are tracked automatically.</li>
      <li>On your 404 template, add <code>data-404</code> to the script tag to report broken URLs.</li>
      <li>Disable features: <code>data-scroll="false"</code>, <code>data-clicks="false"</code> (outbound links &amp; downloads). Track hash routes: <code>data-hash="true"</code>.</li>
      <li><strong>Exclude your own visits:</strong> open <code>https://<?= h($w['domain']) ?>/?pa_ignore=on</code> once in each of your browsers (<code>?pa_ignore=off</code> to undo). Or add your IP in Settings.</li>
    </ul>
  </details>
</section>

<?php if (!is_demo()): $relaySnippet = Relay::snippet($w); ?>
<section class="card pad" id="own-domain">
  <h2>Track from your own domain <span class="sub">(optional)</span></h2>
  <p class="sub">Serve the tracker from <?= h($w['domain']) ?> itself: its pages never mention this dashboard's address, and ad blockers rarely block it. Pick one:</p>
  <details>
    <summary><strong>Any host:</strong> a relay file</summary>
    <ol>
      <li><a class="btn" href="<?= View::url(['p' => 'relay_file']) ?>">Download onsightor.php</a> and put it in the website's main folder, next to its home page.</li>
      <li>Use this tracking line instead of the one above:
        <pre class="code"><?= h($relaySnippet) ?></pre></li>
    </ol>
    <p class="sub">Keep the file private: it holds this install's relay key. If the website is behind Cloudflare, set <code>ONSIGHTOR_BEHIND_CLOUDFLARE</code> to <code>true</code> in it.</p>
  </details>
  <details>
    <summary><strong>nginx</strong> (CloudPanel, a VPS): a few lines in the website's vhost</summary>
    <pre class="code"><?= h(Relay::nginx()) ?></pre>
    <p class="sub">Then use the tracking line shown for the relay file.</p>
  </details>
  <details>
    <summary><strong>WordPress:</strong> the Onsightor plugin</summary>
    <p class="sub">Turn on "Track from this site's own address" in Settings → Onsightor, and paste this relay key there: <code><?= h(Relay::key()) ?></code></p>
  </details>
</section>

<section class="card pad" id="read-key">
  <h2>Show stats in WordPress</h2>
  <p>A read key lets the Onsightor WordPress plugin show this website's visitors, top pages, sources and countries on the WordPress dashboard. It can only read totals: it can't change anything or see single visits.</p>
  <?php if (!empty($newReadKey)): ?>
    <div class="flash warn">Your read key. Copy it now, it won't be shown again:<div class="code"><pre id="rkey"><?= h($newReadKey) ?></pre><button class="btn sm" data-copy="rkey">Copy</button></div>
    Paste it in WordPress under Settings → Onsightor → Read key, with the website ID <code><?= h($w['site_id']) ?></code>.</div>
  <?php endif; ?>
  <form method="post" action="index.php?p=websites" class="inline"<?= ReadKeys::exists((int)$w['id']) ? ' data-confirm="Make a new read key? The current one stops working immediately."' : '' ?>>
    <?= Auth::csrfField() ?><input type="hidden" name="action" value="read_key"><input type="hidden" name="id" value="<?= (int)$w['id'] ?>">
    <button class="btn sm" type="submit"><?= ReadKeys::exists((int)$w['id']) ? 'Make a new read key' : 'Make a read key' ?></button>
  </form>
  <?php if (ReadKeys::exists((int)$w['id'])): ?>
  <form method="post" action="index.php?p=websites" class="inline" data-confirm="Turn off the read key? WordPress will stop showing stats.">
    <?= Auth::csrfField() ?><input type="hidden" name="action" value="read_key_off"><input type="hidden" name="id" value="<?= (int)$w['id'] ?>">
    <button class="btn sm" type="submit">Turn off</button>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="card pad">
  <h2>2. Server-side events (optional)</h2>
  <?php if ($newKey): ?>
    <div class="flash warn">Your API key — copy it now, it will not be shown again:<div class="code"><pre id="key"><?= h($newKey) ?></pre><button class="btn sm" data-copy="key">Copy</button></div></div>
  <?php endif; ?>
  <p>Send events from your PHP code (purchases, sign-ups confirmed on the server). Forward the visitor's IP and user agent to attach the event to their visit, so it gets a traffic source.</p>
  <div class="code"><pre id="php"><?= h('$ch = curl_init(\'' . $base . '/api.php\');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 2,
    CURLOPT_HTTPHEADER => [\'Content-Type: application/json\', \'Authorization: Bearer YOUR_API_KEY\'],
    CURLOPT_POSTFIELDS => json_encode([
        \'site_id\'    => \'' . $w['site_id'] . '\',
        \'event\'      => \'purchase\',
        \'properties\' => [\'value\' => 49, \'currency\' => \'USD\'],
        \'event_id\'   => \'order-\' . $orderId,   // 8–64 chars, prevents duplicates
        \'visitor\'    => [\'ip\' => $_SERVER[\'REMOTE_ADDR\'], \'user_agent\' => $_SERVER[\'HTTP_USER_AGENT\'] ?? \'\'],
    ]),
]);
curl_exec($ch);') ?></pre><button class="btn sm" data-copy="php">Copy</button></div>
  <form method="post" action="index.php?p=websites" class="inline" data-confirm="Generate a new key? The current key stops working immediately.">
    <?= Auth::csrfField() ?><input type="hidden" name="action" value="regen_key"><input type="hidden" name="id" value="<?= (int)$w['id'] ?>">
    <button class="btn sm" type="submit">Generate new API key</button>
  </form>
</section>


<?php if (has_premium()): ?>
<section class="card pad" id="gsc">
  <h2>3. Google Search Console (optional)</h2>
  <?php if (!Gsc::configured()): ?>
    <p class="sub">Connect Search Console in <a href="<?= View::url(['p' => 'settings']) ?>#gsc">Settings</a> first, then choose this website's property here.</p>
  <?php else: ?>
    <?php if ($gscErr): ?><div class="flash warn">Could not list your properties: <?= h($gscErr) ?></div><?php endif; ?>
    <form method="post" action="index.php?p=websites" class="form-inline">
      <?= Auth::csrfField() ?><input type="hidden" name="action" value="gsc_property"><input type="hidden" name="id" value="<?= (int)$w['id'] ?>">
      <?php if ($gscProps): $guess = $w['gsc_property'] ?: Gsc::guessProperty($w['domain'], $gscProps); ?>
        <select name="gsc_property" aria-label="Search Console property">
          <option value="">— none —</option>
          <?php foreach ($gscProps as $gp): ?><option value="<?= h($gp['siteUrl']) ?>" <?= $gp['siteUrl'] === $guess ? 'selected' : '' ?>><?= h($gp['siteUrl']) ?></option><?php endforeach; ?>
        </select>
      <?php else: ?>
        <input name="gsc_property" value="<?= h((string)$w['gsc_property']) ?>" placeholder="sc-domain:<?= h($w['domain']) ?>" size="34">
      <?php endif; ?>
      <button class="btn primary" type="submit">Save</button>
    </form>
    <?php if ($gscProps !== null && !$gscProps): ?><p class="sub">The service account can't see any property yet: add its e-mail as a user in Search Console (Settings → Users and permissions).</p><?php endif; ?>
    <?php if ($w['gsc_property']): ?><p class="sub">Current: <code><?= h($w['gsc_property']) ?></code><?= $w['gsc_synced_at'] ? ' · synced ' . h(View::ago((int)$w['gsc_synced_at'])) : ' · not synced yet' ?></p><?php endif; ?>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php
  $since = time() - 7 * 86400;
  $q = Db::get()->prepare("SELECT COUNT(*) n,
        SUM(ref_kind = 'none') none, SUM(ref_kind = 'self') self, SUM(ref_kind = 'ext') ext,
        SUM(channel = 'search' AND source IN ('Google', 'Google app')) google, SUM(channel IN ('paid', 'email') OR utm_campaign IS NOT NULL) tagged
      FROM sessions WHERE website_id = ? AND started_at >= ? AND ref_kind IS NOT NULL AND pageviews > 0");
  $q->execute([$w['id'], $since]);
  $ra = $q->fetch();
  $rn = (int)$ra['n'];
  $pct = fn($x) => $rn ? (int)round((int)$x / $rn * 100) : 0;
?>
<section class="card pad" id="arrivals">
  <h2>How visits arrive <span class="sub">— last 7 days</span></h2>
  <?php if ($rn < 20): ?>
    <p class="sub">Not enough new visits yet (<?= $rn ?>). This check counts visits recorded since version 1.8.2 — come back after a day of traffic.</p>
  <?php else: ?>
    <table class="tbl compact-tbl">
      <tbody>
        <tr><td>From Google search</td><td class="num"><?= View::num((int)$ra['google']) ?></td><td class="num"><?= $pct($ra['google']) ?>%</td></tr>
        <tr><td>From other websites and apps</td><td class="num"><?= View::num((int)$ra['ext'] - (int)$ra['google']) ?></td><td class="num"><?= $pct((int)$ra['ext'] - (int)$ra['google']) ?>%</td></tr>
        <tr><td>No referrer (typed, bookmarks, apps that hide it)</td><td class="num"><?= View::num((int)$ra['none']) ?></td><td class="num"><?= $pct($ra['none']) ?>%</td></tr>
        <tr><td>From one of your own pages on arrival</td><td class="num"><?= View::num((int)$ra['self']) ?></td><td class="num"><?= $pct($ra['self']) ?>%</td></tr>
      </tbody>
    </table>
    <?php if ($pct($ra['self']) >= 10): ?>
      <p class="flash warn">Many visits start <b>from one of your own pages</b>. That usually means the site sends new visitors to another page first — a JavaScript or meta-refresh redirect, a language or consent redirect, or a plugin that rewrites the URL — and the Google referrer is lost on the way. Look for a redirect on your landing pages; a normal server redirect (301) keeps the referrer.</p>
    <?php elseif ($pct($ra['google']) < 5 && $pct($ra['none']) >= 60): ?>
      <p class="flash warn">Most visits arrive with <b>no referrer</b> and almost none from Google. Browsers can't hide Google this much on their own, so something on the site is likely removing it: check for a <code>Referrer-Policy</code> or <code>&lt;meta name="referrer"&gt;</code> set by a security or cache plugin, and for anything that reloads the page on arrival.</p>
    <?php else: ?>
      <p class="flash ok">This looks normal. Some visits always arrive without a referrer (phones, privacy settings, links pasted from WhatsApp or Telegram), and analytics tools count them as direct.</p>
    <?php endif; ?>
  <?php endif; ?>
</section>

<?php if (has_premium()): ?>
<?php $rs = Recordings::stats((int)$w['id']); ?>
<section class="card pad" id="recordings">
  <h2>4. Session recordings</h2>
  <p><?= !empty($w['rec_enabled']) ? '<strong>On</strong> — ' . (int)$w['rec_sample'] . '% of visitors' : '<strong>Off</strong>' ?> · <?= (int)$rs['n'] ?> recording<?= (int)$rs['n'] === 1 ? '' : 's' ?> stored.
    <a href="<?= h(View::url(['p' => 'settings'])) ?>#rec-<?= (int)$w['id'] ?>">Change recording settings</a></p>
</section>
<?php endif; ?>

<form method="post" action="index.php?p=websites" class="card pad form">
  <h2>Settings</h2>
  <?= Auth::csrfField() ?><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= (int)$w['id'] ?>">
  <div class="row">
    <label>Name<input name="name" value="<?= h($w['name']) ?>" maxlength="80" required></label>
    <label>Domain<input name="domain" value="<?= h($w['domain']) ?>" required></label>
    <label>Timezone<select name="timezone"><?php foreach (DateTimeZone::listIdentifiers() as $tz): ?>
        <option <?= $tz === $w['timezone'] ? 'selected' : '' ?>><?= h($tz) ?></option><?php endforeach; ?></select></label>
  </div>
  <label>Telegram alert after (hours without data) <span class="sub">— leave empty to use the default (<?= h(Db::setting('alert_hours', '24')) ?> h), 0 = never alert for this website</span>
    <input type="number" name="alert_hours" min="0" max="720" value="<?= $w['alert_hours'] === null ? '' : (int)$w['alert_hours'] ?>" placeholder="default"></label>
  <label>Query parameters to keep in page URLs <span class="sub">(comma separated, e.g. <code>page,lang</code>). All others are removed for privacy; UTM tags are always read.</span>
    <input name="keep_params" value="<?= h($w['keep_params']) ?>" placeholder="page,lang"></label>
  <button class="btn primary" type="submit">Save</button>
</form>
<form method="post" action="index.php?p=websites" class="card pad form-inline icon-row">
  <?= Auth::csrfField() ?><input type="hidden" name="action" value="favicon"><input type="hidden" name="id" value="<?= (int)$w['id'] ?>">
  <?= View::siteIcon($w, 32) ?><span><strong>Website icon</strong><br><span class="sub"><?= $w['favicon'] ? 'Taken from ' . h($w['domain']) . ($w['favicon_at'] ? ', ' . h(View::ago((int)$w['favicon_at'])) : '') : 'No icon found yet — a coloured letter is shown.' . (($fe = Db::setting('favicon_error_' . (int)$w['id'], '')) ? ' Last try: ' . h($fe) . '.' : '') ?> Refreshed weekly.</span></span>
  <button class="btn sm" type="submit">Refresh icon</button>
</form>

<form method="post" action="index.php?p=websites" class="card pad form danger">
  <h2>Delete website</h2>
  <p>Deletes the website and <strong>all</strong> its collected data. This cannot be undone.</p>
  <?= Auth::csrfField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$w['id'] ?>">
  <div class="row"><label>Type DELETE to confirm<input name="confirm" autocomplete="off"></label></div>
  <button class="btn danger" type="submit">Delete website and data</button>
</form>
