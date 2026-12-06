<?php /** @var array $sites @var array $today */ ?>
<div class="top"><h1>Websites</h1></div>

<?php if ($sites): ?>
<section class="card">
  <table class="tbl">
    <thead><tr><th>Website</th><th>Tracking</th><th class="r">Visitors today</th><th class="r">Pageviews today</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($sites as $s):
        $last = (int)($s['last_event_at'] ?? 0);
        [$cls, $txt] = !$last ? ['wait', 'Waiting for first hit'] : (time() - $last < 86400 * 2 ? ['ok', 'Receiving data · ' . View::ago($last)] : ['warn', 'No data since ' . View::ago($last)]); ?>
      <tr>
        <td><a class="site-link" href="<?= View::url(['p' => 'overview', 'site' => $s['id']]) ?>"><?= View::siteIcon($s, 20) ?><strong><?= h($s['name']) ?></strong></a><br><span class="sub mono"><?= h($s['domain']) ?></span></td>
        <td><span class="status <?= $cls ?>"><?= h($txt) ?></span></td>
        <td class="r"><?= View::num($today[$s['id']]['visitors']) ?></td>
        <td class="r"><?= View::num($today[$s['id']]['pageviews']) ?></td>
        <td class="r"><a class="btn sm" href="<?= View::url(['p' => 'website', 'id' => $s['id']]) ?>">Settings &amp; code</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>

<?php if (!Sites::canAdd()): ?>
<section class="card pad">
  <h2>Add a website</h2>
  <p>The free version tracks up to <?= Sites::FREE_LIMIT ?> websites, and you're using all <?= Sites::FREE_LIMIT ?>. To track another one, delete a website you no longer need, or upgrade to Premium when it's available.</p>
</section>
<?php else: ?>
<form method="post" action="index.php?p=websites" class="card pad form">
  <h2><?= $sites ? 'Add a website' : 'Add your first website' ?></h2>
  <?php if (Sites::limit() !== null): ?><p class="sub"><?= Sites::count() ?> of <?= Sites::limit() ?> websites in the free version.</p><?php endif; ?>
  <?= Auth::csrfField() ?><input type="hidden" name="action" value="create">
  <div class="row">
    <label>Name<input name="name" maxlength="80" placeholder="My blog" required></label>
    <label>Domain<input name="domain" placeholder="example.com" required></label>
    <label>Timezone
      <select name="timezone"><?php foreach (DateTimeZone::listIdentifiers() as $tz): ?>
        <option <?= $tz === config('timezone', 'UTC') ? 'selected' : '' ?>><?= h($tz) ?></option><?php endforeach; ?>
      </select></label>
  </div>
  <p class="sub">Subdomains of the domain (www, blog., shop.) are tracked automatically.</p>
  <button class="btn primary" type="submit">Add website</button>
</form>
<?php endif; ?>
