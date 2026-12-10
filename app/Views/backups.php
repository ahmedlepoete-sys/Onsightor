<?php
/** @var array $cb settings @var array $status @var ?array $remote @var ?string $remoteErr @var array $local @var ?string $dbxLink Dropbox sign-in link */
$dests = CloudBackup::DESTS;
$ready = CloudBackup::ready($cb);
$scopeNames = ['essentials' => 'Essential files only', 'everything' => 'Everything', 'custom' => 'Everything except…'];
$mb = fn(int $b) => $b >= 1048576 ? number_format($b / 1048576, 1) . ' MB' : max(1, (int)round($b / 1024)) . ' KB';
?>
<div class="top"><div><h1>Backups</h1><span class="sub">Automatic copies of your analytics in Dropbox, S3-compatible storage or on an FTP/SFTP server. Free in every edition.</span></div></div>

<section class="card pad">
  <h2>Status</h2>
  <table class="tbl kv">
    <tr><th>Destination</th><td><?= $cb['dest'] !== '' ? h(CloudBackup::place($cb)) . ($ready ? '' : ' <span class="status warn">not connected yet</span>') : 'Not set up yet: choose one below.' ?></td></tr>
    <tr><th>Schedule</th><td><?= $cb['schedule'] === 'off' ? 'Off (backups only when you click “Back up now”)' : (['hourly' => 'Every hour', 'weekly' => 'Every week'][$cb['schedule']] ?? 'Every day') ?>, <?= h($scopeNames[$cb['scope']]) ?>, keeping the newest <?= (int)$cb['keep'] ?></td></tr>
    <tr><th>Last backup</th><td><?php if (!empty($status['last_ok'])): ?><?= h(date('j M Y H:i', (int)$status['last_ok'])) ?> <span class="sub">(<?= h(View::ago((int)$status['last_ok'])) ?>)</span><?php else: ?>none yet<?php endif; ?>
      <?php if (!empty($status['tried']) && empty($status['ok']) && !empty($status['msg'])): ?><div class="flash err">The last attempt (<?= h(date('j M H:i', (int)$status['tried'])) ?>) failed: <?= h($status['msg']) ?></div><?php endif; ?></td></tr>
  </table>
  <?php if ($ready): ?>
  <form method="post" action="index.php?p=backups" class="inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="run"><button class="btn primary" type="submit">Back up now</button></form>
  <?php endif; ?>
  <p class="sub">Backups run by themselves with the hourly cron job, or when the dashboard opens if cron is not set up. Backups are not encrypted: keep the destination private.</p>
</section>

<section class="card pad">
  <h2>What to back up</h2>
  <form method="post" action="index.php?p=backups" class="form bk-form"><?= Auth::csrfField() ?><input type="hidden" name="action" value="save">
    <label class="check"><input type="radio" name="scope" value="essentials" <?= $cb['scope'] === 'essentials' ? 'checked' : '' ?>> <span><strong>Essential files only</strong> (recommended, small): the database, config/config.php (secret key, time zone, proxy)<?= has_premium() ? ' and the Search Console key (config/gsc-service-account.json)' : '' ?></span></label>
    <label class="check"><input type="radio" name="scope" value="everything" <?= $cb['scope'] === 'everything' ? 'checked' : '' ?>> <span><strong>Everything</strong>: the whole Onsightor folder: the essential files and the app’s code.</span></label>
    <label class="check"><input type="radio" name="scope" value="custom" <?= $cb['scope'] === 'custom' ? 'checked' : '' ?>> <span><strong>Everything except…</strong> (you choose)</span></label>
    <div class="bk-except">
      <?php foreach (BackupArchive::OPTIONAL as $k => $label): $prem = $k === 'search_console' && !has_premium(); ?>
        <label class="check"><input type="checkbox" name="exclude[]" value="<?= h($k) ?>" <?= in_array($k, $cb['exclude'], true) ? 'checked' : '' ?> <?= $prem ? 'disabled' : '' ?>> Leave out <?= h($label) ?><?= $prem ? ' <span class="sub">(Premium)</span>' : '' ?></label>
      <?php endforeach; ?>
      <span class="sub">The database is always included.</span>
    </div>
    <p class="sub">Never included: the city and country databases, cached icons, logs and session recordings (Onsightor downloads or rebuilds them by itself, or they are not worth keeping), and local backup copies. A restore puts back the database and settings, never code: the app’s code always comes from the Onsightor download.</p>

    <h2>Where to</h2>
    <div class="bk-dest">
      <?php foreach ($dests as $k => $label): ?><label class="check"><input type="radio" name="dest" value="<?= $k ?>" <?= $cb['dest'] === $k ? 'checked' : '' ?>> <?= h($label) ?></label><?php endforeach; ?>
      <label class="check bk-folder"><input type="checkbox" name="use_folder" value="1" <?= $cb['use_folder'] ? 'checked' : '' ?>> Put backups in a folder named <strong><?= h(CloudBackup::FOLDER) ?></strong></label>

      <fieldset class="bk-f bk-dropbox"><legend>Dropbox</legend>
        <?php if ($cb['dropbox']['refresh_token'] !== ''): ?>
          <p><span class="status ok">Connected</span> Backups go to your Dropbox, in Apps › <?= h(BackupDropbox::APP_KEY !== '' ? 'Onsightor' : '(your app’s name)') ?><?= $cb['use_folder'] ? ' › ' . h(CloudBackup::FOLDER) : '' ?>.</p>
          <label class="check"><input type="checkbox" name="dbx_remove" value="1"> Disconnect Dropbox when I save</label>
        <?php else: ?>
          <?php if (BackupDropbox::APP_KEY === ''): ?>
          <label>Dropbox app key<input name="dropbox[app_key]" value="<?= h($cb['dropbox']['app_key']) ?>" autocomplete="off" spellcheck="false"></label>
          <span class="sub">Create a free app at dropbox.com/developers (App folder access, files.content.write and files.content.read), then save. The guide shows each step.</span>
          <?php endif; ?>
          <?php if ($dbxLink): ?>
          <p><a class="btn" href="<?= h($dbxLink) ?>" target="_blank" rel="noopener noreferrer">Get Dropbox auth code</a> <span class="sub">Opens Dropbox: sign in, click Allow and copy the code it shows.</span></p>
          <label>Dropbox auth code<input name="dropbox[code]" placeholder="Paste the code here, then Save" autocomplete="off" spellcheck="false"></label>
          <?php endif; ?>
        <?php endif; ?>
        <label>Sub-folder (optional, for several copies of Onsightor)<input name="dropbox[folder]" value="<?= h($cb['dropbox']['folder']) ?>" placeholder="for example stats-example-com"></label>
        <p class="sub">Onsightor only gets its own app folder in your Dropbox, nothing else.</p>
      </fieldset>

      <fieldset class="bk-f bk-s3"><legend>S3-compatible storage</legend>
        <p class="sub">Amazon S3, Cloudflare R2, Backblaze B2, Wasabi, DigitalOcean Spaces, Scaleway, MinIO and others.</p>
        <div class="row">
          <label>Endpoint<input name="s3[endpoint]" value="<?= h($cb['s3']['endpoint']) ?>" placeholder="https://s3.eu-central-1.amazonaws.com" spellcheck="false"></label>
          <label>Region<input name="s3[region]" value="<?= h($cb['s3']['region']) ?>" placeholder="eu-central-1 (R2: auto)" spellcheck="false"></label>
        </div>
        <div class="row">
          <label>Bucket<input name="s3[bucket]" value="<?= h($cb['s3']['bucket']) ?>" spellcheck="false"></label>
          <label>Sub-folder (optional)<input name="s3[folder]" value="<?= h($cb['s3']['folder']) ?>" spellcheck="false"></label>
        </div>
        <div class="row">
          <label>Access key ID<input name="s3[access_key]" value="<?= h($cb['s3']['access_key']) ?>" autocomplete="off" spellcheck="false"></label>
          <label>Secret access key<input type="password" name="s3[secret_key]" placeholder="<?= $cb['s3']['secret_key'] !== '' ? 'saved (leave empty to keep)' : '' ?>" autocomplete="new-password"></label>
        </div>
        <label class="check"><input type="checkbox" name="s3[path_style]" value="1" <?= $cb['s3']['path_style'] ? 'checked' : '' ?>> Path-style addresses (works with most providers; untick only if yours asks for bucket.host addresses)</label>
        <p class="sub">Give the key access to this bucket only, with permission to list, read, write and delete files.</p>
      </fieldset>

      <fieldset class="bk-f bk-ftp"><legend>FTP, FTPS or SFTP server</legend>
        <div class="row">
          <label>Protocol<select name="ftp[protocol]"><?php foreach (['sftp' => 'SFTP (SSH, recommended)', 'ftps' => 'FTPS (FTP over TLS)', 'ftp' => 'FTP (not encrypted)'] as $k => $l): ?><option value="<?= $k ?>" <?= $cb['ftp']['protocol'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
          <label>Server<input name="ftp[host]" value="<?= h($cb['ftp']['host']) ?>" placeholder="backup.example.com" spellcheck="false"></label>
          <label>Port<input name="ftp[port]" value="<?= h($cb['ftp']['port']) ?>" placeholder="default" inputmode="numeric" size="6"></label>
        </div>
        <div class="row">
          <label>User<input name="ftp[user]" value="<?= h($cb['ftp']['user']) ?>" autocomplete="off" spellcheck="false"></label>
          <label>Password<input type="password" name="ftp[password]" placeholder="<?= $cb['ftp']['password'] !== '' ? 'saved (leave empty to keep)' : '' ?>" autocomplete="new-password"></label>
          <label>Sub-folder (optional)<input name="ftp[folder]" value="<?= h($cb['ftp']['folder']) ?>" spellcheck="false"></label>
        </div>
        <label>SFTP server key fingerprint (optional, MD5)<input name="ftp[host_md5]" value="<?= h($cb['ftp']['host_md5']) ?>" placeholder="for example 3c:7a:…" spellcheck="false"></label>
        <p class="sub">The folder is created if needed, inside the folder the user logs in to. The fingerprint makes sure Onsightor only ever talks to your server; your host shows it in the SSH settings.</p>
      </fieldset>
    </div>

    <h2>When</h2>
    <div class="row">
      <label>Schedule<select name="schedule"><?php foreach (['hourly' => 'Every hour', 'daily' => 'Every day', 'weekly' => 'Every week', 'off' => 'Off (only when I click)'] as $k => $l): ?><option value="<?= $k ?>" <?= $cb['schedule'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
      <label>Backups to keep at the destination<input type="number" name="keep" min="1" max="365" value="<?= (int)$cb['keep'] ?>"></label>
    </div>
    <p class="sub">With every hour, keep 48 or more to cover two days. Older backups made by Onsightor are removed from the destination; other files there are never touched.<?= Alerts::configured() ? ' If a backup fails, you get a Telegram message.' : ' Connect Telegram alerts in Settings to be told when a backup fails.' ?></p>
    <div class="btns"><button class="btn primary" type="submit">Save</button><button class="btn" type="submit" name="test" value="1">Save and test the connection</button></div>
  </form>

</section>

<section class="card pad" id="restore">
  <h2>Restore</h2>
  <p>Pick a backup, then choose what to put back. A full safety copy of how things are now is kept first (in storage/backups, named before-restore-…), so a restore can be undone. You may need to sign in again afterwards, with the account from the backup.</p>
  <?php
  $rows = [];
  foreach ($remote ?? [] as $f) $rows[] = $f + ['where' => 'remote'];
  foreach ($local as $f) $rows[] = $f + ['where' => 'local', 'scope' => str_starts_with($f['name'], 'before-restore-') ? 'safety copy' : (preg_match('~-(essentials|everything|custom)\.zip$~', $f['name'], $m) ? $m[1] : '')];
  ?>
  <?php if ($remoteErr): ?><div class="flash err">Could not list the backups at <?= h(CloudBackup::label($cb)) ?>: <?= h($remoteErr) ?></div><?php endif; ?>
  <?php if (!$rows): ?><p class="sub">No backups yet.</p><?php else: ?>
  <table class="tbl bk-list">
    <thead><tr><th>Date</th><th>Size</th><th>Type</th><th>Where</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $i => $f): ?>
      <tr>
        <td><?= $f['time'] ? h(date('j M Y H:i', (int)$f['time'])) : '—' ?></td>
        <td><?= $f['size'] ? $mb((int)$f['size']) : '—' ?></td>
        <td><?= h(ucfirst(str_replace('custom', 'everything except…', (string)$f['scope']))) ?></td>
        <td><?= $f['where'] === 'remote' ? h(CloudBackup::label($cb)) : 'This server' ?></td>
        <td><details class="bk-restore"><summary class="btn sm">Restore…</summary>
          <form method="post" action="index.php?p=backups" class="form"><?= Auth::csrfField() ?><input type="hidden" name="action" value="restore">
            <input type="hidden" name="where" value="<?= $f['where'] ?>"><input type="hidden" name="name" value="<?= h($f['name']) ?>">
            <label class="check"><input type="radio" name="mode" value="all" checked> Restore everything in this backup</label>
            <label class="check"><input type="radio" name="mode" value="essential"> Restore database and settings only</label>
            <input type="password" name="password" placeholder="Your password" autocomplete="current-password" required aria-label="Your password">
            <button class="btn primary sm" type="submit">Restore this backup</button>
          </form></details></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <h3>From a file</h3>
  <form method="post" action="index.php?p=backups" enctype="multipart/form-data" class="form"><?= Auth::csrfField() ?><input type="hidden" name="action" value="restore_upload">
    <input type="file" name="backup" accept=".zip" required aria-label="Backup file">
    <label class="check"><input type="radio" name="mode" value="all" checked> Restore everything in this backup</label>
    <label class="check"><input type="radio" name="mode" value="essential"> Restore database and settings only</label>
    <input type="password" name="password" placeholder="Your password" autocomplete="current-password" required aria-label="Your password">
    <button class="btn" type="submit">Upload and restore</button>
    <span class="sub">This server accepts uploads up to <?= h((string)ini_get('upload_max_filesize')) ?>. For a bigger file, put it in storage/backups over SFTP: it then appears in the list above.</span>
  </form>
</section>
