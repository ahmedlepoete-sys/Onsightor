<?php /** @var ?array $preview @var ?string $blocked @var array $backups @var array $history */ ?>
<div class="top"><div><h1>Updates</h1><span class="sub">Installed version <strong><?= APP_VERSION ?></strong></span></div></div>

<?php if ($blocked): ?><div class="flash err"><?= h($blocked) ?></div><?php endif; ?>

<?php if ($preview): $m = $preview['manifest']; $pl = $preview['plan']; ?>
<section class="card pad">
  <h2>Ready to install version <?= h($m['version']) ?></h2>
  <p>Package verified: every file matches its checksum.<?= !empty($m['released']) ? ' Released ' . h($m['released']) . '.' : '' ?></p>
  <?php if (!empty($m['notes'])): ?><div class="notes"><?= nl2br(h($m['notes'])) ?></div><?php endif; ?>
  <table class="tbl kv">
    <tr><th>From → to</th><td><?= APP_VERSION ?> → <?= h($m['version']) ?><?= version_compare($m['version'], APP_VERSION, '<') ? ' <span class="status warn">older than installed</span>' : (version_compare($m['version'], APP_VERSION, '=') ? ' <span class="status warn">same version (repair)</span>' : '') ?></td></tr>
    <tr><th>Files to replace</th><td><?= count($pl['changed']) ?></td></tr>
    <tr><th>New files</th><td><?= count($pl['added']) ?></td></tr>
    <tr><th>Files to delete</th><td><?= count($pl['delete']) ?></td></tr>
    <tr><th>Already up to date</th><td><?= count($pl['same']) ?></td></tr>
    <?php if ($pl['skipped']): ?><tr><th>Kept as is</th><td><?= h(implode(', ', $pl['skipped'])) ?></td></tr><?php endif; ?>
  </table>
  <?php if ($pl['changed'] || $pl['added'] || $pl['delete']): ?>
  <details><summary>Show file list</summary><ul class="files">
    <?php foreach ($pl['changed'] as $f): ?><li><span class="tag">changed</span> <span class="mono"><?= h($f) ?></span></li><?php endforeach; ?>
    <?php foreach ($pl['added'] as $f): ?><li><span class="tag">new</span> <span class="mono"><?= h($f) ?></span></li><?php endforeach; ?>
    <?php foreach ($pl['delete'] as $f): ?><li><span class="tag del">delete</span> <span class="mono"><?= h($f) ?></span></li><?php endforeach; ?>
  </ul></details>
  <?php endif; ?>
  <p class="sub">Before installing, your current files and the database are backed up automatically. Your settings, data, GeoIP file and <code>config/</code> are never touched.</p>
  <div class="btns">
    <form method="post" action="index.php?p=updates" class="inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="install">
      <button class="btn primary" type="submit" <?= $blocked || (!$pl['changed'] && !$pl['added'] && !$pl['delete']) ? 'disabled' : '' ?>>Install update</button></form>
    <form method="post" action="index.php?p=updates" class="inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="discard"><button class="btn" type="submit">Cancel</button></form>
  </div>
</section>
<?php else: ?>
<?php if ($upd = UpdateCheck::available()): ?>
<section class="card pad upd-ready" id="new">
  <h2>Onsightor <?= h($upd['version']) ?> is available</h2>
  <p>You have <?= APP_VERSION ?>.<?= $upd['released'] !== '' ? ' Released ' . h($upd['released']) . '.' : '' ?></p>
  <?php if ($upd['notes'] !== ''): ?><div class="notes"><?= nl2br(h($upd['notes'])) ?></div><?php endif; ?>
  <form method="post" action="index.php?p=updates" class="form-inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="auto">
    <input type="password" name="password" placeholder="Your password" autocomplete="current-password" required aria-label="Your password">
    <button class="btn primary" type="submit" <?= $blocked ? 'disabled' : '' ?>>Update now</button>
  </form>
  <p class="sub">Downloads the signed package from onsightor.com and checks it, backs up the files it changes and your database, then installs. Your settings, data and <code>config/</code> are never touched, and you can roll back in one click.</p>
</section>
<?php elseif (UpdateCheck::enabled()): ?>
<section class="card pad">
  <p class="row-between"><span>You have the newest version<?= UpdateCheck::lastChecked() ? ' (checked ' . h(date('j M H:i', UpdateCheck::lastChecked())) . ')' : '' ?>.</span>
  <form method="post" action="index.php?p=updates" class="inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="check"><button class="btn sm" type="submit">Check now</button></form></p>
</section>
<?php endif; ?>
<?php if (UpdateCheck::canLink()): $pk = UpdateCheck::privateKey(); ?>
<section class="card pad form" id="private-updates">
  <h2>Automatic updates</h2>
  <?php if ($pk === ''): ?>
  <p>Link this private copy to its private release channel on onsightor.com: it then checks once a day and shows a bell when a newer version is waiting, and installs it in one click. A newer version always contains every earlier change, so even after a long pause one update brings you fully up to date.</p>
  <p class="sub">Create the key in onsightor.com Admin → Updates → Private app, then paste it here. Releases there are private (the key is needed to see or download them) and must carry your signature.</p>
  <?php else: ?>
  <p>Linked to onsightor.com: checked once a day<?= UpdateCheck::lastChecked() ? ', last ' . h(date('j M H:i', UpdateCheck::lastChecked())) : '' ?>.</p>
  <?php endif; ?>
  <form method="post" action="index.php?p=updates" class="form-inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="private_key">
    <input type="password" name="key" placeholder="<?= $pk === '' ? 'pk_… private update key' : 'Linked (paste a new key to replace it)' ?>" autocomplete="off" aria-label="Private update key">
    <button class="btn primary" type="submit">Save key</button>
    <?php if ($pk !== ''): ?><button class="btn" type="submit" name="unlink" value="1">Unlink</button><?php endif; ?>
  </form>
</section>
<?php endif; ?>
<form method="post" action="index.php?p=updates" enctype="multipart/form-data" class="card pad form">
  <h2><?= UpdateCheck::supported() ? 'Install an update from a file' : 'Install an update' ?></h2>
  <p>Upload the update <code>.zip</code> you received. It is checked before anything changes, and you will see what it contains before installing.</p>
  <?= Auth::csrfField() ?><input type="hidden" name="action" value="upload">
  <div class="row">
    <label>Update package (.zip)<input type="file" name="package" accept=".zip,application/zip" required></label>
    <label>Your password<input type="password" name="password" autocomplete="current-password" required></label>
  </div>
  <button class="btn primary" type="submit" <?= $blocked ? 'disabled' : '' ?>>Upload and check</button>
  <p class="sub">Max upload on this server: <?= h((string)ini_get('upload_max_filesize')) ?>.</p>
</form>
<?php endif; ?>

<section class="card pad">
  <h2>Roll back</h2>
  <?php if (!$backups): ?><p class="sub">No updates installed from here yet. The last 5 updates can be undone.</p>
  <?php else: ?>
  <table class="tbl">
    <thead><tr><th>Update</th><th>Installed</th><th>Files</th><th></th></tr></thead>
    <tbody><?php foreach ($backups as $b): ?>
      <tr><td><?= h($b['from']) ?> → <strong><?= h($b['to']) ?></strong></td>
        <td><?= h(date('j M Y H:i', (int)$b['at'])) ?></td>
        <td><?= count($b['changed']) ?> changed, <?= count($b['added']) ?> new, <?= count($b['deleted']) ?> deleted</td>
        <td class="r"><?php if (!empty($b['rolled_back'])): ?><span class="sub">rolled back <?= h(date('j M H:i', (int)$b['rolled_back'])) ?></span>
          <?php else: ?>
          <form method="post" action="index.php?p=updates" class="form-inline" data-confirm="Restore the files of version <?= h($b['from']) ?>?"><?= Auth::csrfField() ?>
            <input type="hidden" name="action" value="rollback"><input type="hidden" name="id" value="<?= h($b['id']) ?>">
            <input type="password" name="password" placeholder="Password" required class="sm">
            <button class="btn sm" type="submit">Roll back to <?= h($b['from']) ?></button></form>
          <?php endif; ?></td></tr>
    <?php endforeach; ?></tbody>
  </table>
  <p class="sub">Rolling back restores program files only; your collected data stays. A database copy from before each update is in <code>storage/backups/</code>.</p>
  <?php endif; ?>
</section>

<?php if ($history): ?>
<section class="card pad">
  <h2>History</h2>
  <ul class="help">
    <?php foreach (array_slice($history, 0, 10) as $hst): ?>
      <li><?= h(date('j M Y H:i', (int)$hst['at'])) ?> — <?= $hst['action'] === 'rollback' ? 'Rolled back' : 'Updated' ?> <?= h($hst['from']) ?> → <?= h($hst['to']) ?><?= isset($hst['files']) ? ' (' . (int)$hst['files'] . ' files)' : '' ?></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
