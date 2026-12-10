<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';

Security::sendPageHeaders();

if (is_installed()) {
    http_response_code(403);
    exit('<!doctype html><meta charset="utf-8"><title>Installer locked</title><p style="font:15px system-ui;margin:40px">'
        . h(app_name()) . ' is already installed. The installer is locked. <a href="index.php">Go to the dashboard</a>.<br><br>'
        . 'You can delete <code>install.php</code> from the server.</p>');
}

// Create the runtime folders if the upload didn't include them (some zip tools drop empty folders)
foreach (['storage', 'storage/logs', 'storage/backups', 'storage/updates', 'storage/favicons', 'storage/recordings', 'database', 'database/geo'] as $d) {
    if (!is_dir(APP_ROOT . '/' . $d)) @mkdir(APP_ROOT . '/' . $d, 0750, true);
}

session_name('pa_install');
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));

$https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$sqliteVer = class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)
    ? (new PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn() : null;
$exposed = ServerGuide::appExposed();      // the app folder (not just public/) has web addresses
$apache = ServerGuide::readsHtaccess();

/**
 * Real test: drop a temporary file in database/ and try to download it over HTTP.
 * @return bool|null true = protected, false = downloadable, null = could not test
 */
function probe_private(bool $https): ?bool
{
    $token = bin2hex(random_bytes(8));
    $file = APP_ROOT . '/database/_probe-' . $token . '.txt';
    if (@file_put_contents($file, $token) === false) return null;
    $appPath = ServerGuide::appPath();
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $scheme = $https ? 'https' : 'http';
    $url = $scheme . '://' . $host . $appPath . '/database/_probe-' . $token . '.txt';
    $result = null;
    $hostOnly = preg_replace('~:\d+$~', '', $host);
    $port = (int)($_SERVER['SERVER_PORT'] ?? ($https ? 443 : 80));
    // Through the public address first (what visitors see, Varnish and proxies included), then straight to this server.
    foreach ([false, true] as $local) {
        $body = null; $code = 0;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_FOLLOWLOCATION => false];
            if ($local) $opts += [CURLOPT_RESOLVE => [$hostOnly . ':' . $port . ':127.0.0.1'], CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0];
            curl_setopt_array($ch, $opts);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
        } elseif (!$local) {
            $ctx = stream_context_create(['http' => ['timeout' => 4, 'ignore_errors' => true, 'follow_location' => 0]]);
            $body = @file_get_contents($url, false, $ctx);
            if (isset($http_response_header[0]) && preg_match('~\s(\d{3})\s~', $http_response_header[0], $m)) $code = (int)$m[1];
        }
        if ($code === 0) continue;                       // could not connect this way
        $result = !($code === 200 && is_string($body) && str_contains($body, $token));
        break;
    }
    @unlink($file);
    return $result;
}

// Where the data (database, backups, logs, sessions) will live. When the app folder is reachable from the web,
// keep the data outside the website if the host allows it: then nothing needs to be configured.
$dataDir = null;
if ($exposed) {
    $dataDir = ServerGuide::outsideDataDir();
}
$probe = $exposed ? probe_private($https) : null;
// Protected when: the web root is public/, the data is outside the website, or the download test was refused.
$privateOk = !$exposed || $dataDir !== null || $probe === true || ($probe === null && $apache);
$guide = null;   // ready-to-paste lines for nginx when they are needed (or useful)
if ($exposed && !$apache && $probe !== true) {
    $guide = ['lines' => ServerGuide::nginxLines(), 'steps' => ServerGuide::nginxSteps(), 'required' => $dataDir === null];
}
$privateNote = !$exposed ? 'The web root is the public folder: nothing private can be reached from the web.'
    : ($dataDir !== null ? 'Your data (database, backups, logs) will be kept outside the website, in ' . $dataDir . ', where nobody can download it. Nothing to configure.'
    . ($guide ? ' Optional: the app\'s own folders can still be opened from the web (they hold no data); the line below hides them too.' : '')
    : ($probe === true ? 'Download test refused: the private folders are blocked by the server.'
    : ($probe === false ? 'Download test SUCCEEDED: anyone could download your database. ' . ($apache ? 'The .htaccess files are being ignored: ask your host to allow .htaccess (AllowOverride All), or set the web root to the public folder.' : 'Block the private folders as shown below, then click Check again.')
    : ($apache ? 'Could not run the download test; the .htaccess files block the private folders on Apache and LiteSpeed.'
    : 'Could not run the download test automatically. Block the private folders as shown below, then click Check again.'))));

$checks = [
    ['PHP 8.2 or newer', PHP_VERSION_ID >= 80200, 'Running PHP ' . PHP_VERSION, true],
    ['PDO SQLite driver', $sqliteVer !== null, $sqliteVer ? 'SQLite ' . $sqliteVer : 'Enable the pdo_sqlite extension', true],
    ['SQLite 3.35 or newer', $sqliteVer !== null && version_compare($sqliteVer, '3.35.0', '>='), (string)$sqliteVer, true],
    ['mbstring extension', extension_loaded('mbstring'), '', true],
    ['config/ is writable', is_writable(APP_ROOT . '/config'), APP_ROOT . '/config', true],
    ['database/ is writable', is_writable(APP_ROOT . '/database'), APP_ROOT . '/database', true],
    ['storage/ is writable', $dataDir !== null || (is_writable(APP_ROOT . '/storage') && is_writable(APP_ROOT . '/storage/logs')), $dataDir !== null ? $dataDir . '/storage' : APP_ROOT . '/storage', true],
    ['Private folders are not public', $privateOk, $privateNote, true],
    ['HTTPS', $https, $https ? '' : 'Strongly recommended — sign-in cookies are only marked secure over HTTPS.', false],
    ['intl extension (country names)', extension_loaded('intl'), extension_loaded('intl') ? '' : 'Optional — country codes are shown instead of names.', false],
];
$blocking = array_filter($checks, fn($c) => $c[3] && !$c[1]);

$scheme = $https ? 'https' : 'http';
$defaultUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$defaultProxy = !empty($_SERVER['HTTP_CF_CONNECTING_IP']) ? 'cloudflare' : 'none';
$errors = [];
$v = ['username' => 'admin', 'app_url' => $defaultUrl, 'timezone' => date_default_timezone_get(), 'trusted_proxy' => $defaultProxy];

// ---------------------------------------------------------------- restore from a backup (new server)
// Instead of creating an account: upload a backup, use one already in storage/backups, or fetch one from Dropbox.
$restoreErr = null;
$rdbx = $_SESSION['rdbx'] ?? null;          // ['key', 'verifier'?, 'url'?, 'token'?, 'folder']
$rdbxList = null;
$serverFiles = [];
foreach (array_unique(array_filter([APP_ROOT . '/storage/backups', $dataDir !== null ? $dataDir . '/storage/backups' : null])) as $d) {
    foreach (BackupRestore::localFiles($d) as $f) $serverFiles[$f['name']] = $f;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['restore']) && !$blocking) {
    try {
        if (!hash_equals($_SESSION['csrf'], (string)($_POST['_csrf'] ?? ''))) throw new RuntimeException('Session expired, try again.');
        $ra = (string)$_POST['restore'];
        if ($ra === 'dbx_key') {
            $key = trim((string)($_POST['app_key'] ?? ''));
            if (!preg_match('~^[A-Za-z0-9]{5,40}$~', $key)) throw new RuntimeException('Enter the Dropbox app key you used on the old server.');
            $_SESSION['rdbx_key'] = $key;
        } elseif ($ra === 'dbx_code') {
            $key = BackupDropbox::APP_KEY !== '' ? BackupDropbox::APP_KEY : (string)($_SESSION['rdbx_key'] ?? '');
            $sub = trim((string)($_POST['folder'] ?? ''), '/ ');
            $folder = !empty($_POST['use_folder']) ? CloudBackup::FOLDER . ($sub !== '' ? '/' . $sub : '') : $sub;
            $_SESSION['rdbx'] = $rdbx = ['key' => $key, 'token' => BackupDropbox::finish($key, (string)($_POST['code'] ?? '')), 'folder' => $folder];
        } elseif ($ra === 'dbx_reset') {
            unset($_SESSION['rdbx'], $_SESSION['rdbx_key']); $rdbx = null;
        } elseif ($ra === 'go') {
            if (edition() !== 'full' && empty($_POST['accept'])) throw new RuntimeException('Please accept the Onsightor Free Licence to install.');
            $appUrl = rtrim(trim((string)($_POST['app_url'] ?? $defaultUrl)), '/');
            if (!filter_var($appUrl, FILTER_VALIDATE_URL)) throw new RuntimeException('Enter the full URL of this folder, e.g. https://stats.example.com');
            @set_time_limit(0);
            $zip = BackupArchive::tmpDir() . '/incoming-' . bin2hex(random_bytes(4)) . '.zip';
            $src = (string)($_POST['source'] ?? '');
            try {
                if ($src === 'upload') {
                    $f = $_FILES['backup'] ?? null;
                    if (!$f || ($f['error'] ?? 4) !== UPLOAD_ERR_OK) throw new RuntimeException(in_array((int)($f['error'] ?? 4), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'The file is larger than this server accepts (' . ini_get('upload_max_filesize') . '). Put it in storage/backups instead and reload this page.' : 'Choose your backup .zip file.');
                    if (!move_uploaded_file($f['tmp_name'], $zip)) throw new RuntimeException('Could not save the upload.');
                } elseif ($src === 'server') {
                    $name = basename((string)($_POST['name_server'] ?? ''));
                    if (!isset($serverFiles[$name]) || !copy($serverFiles[$name]['path'], $zip)) throw new RuntimeException('Choose one of the backups found on this server.');
                } elseif ($src === 'dropbox' && !empty($rdbx['token'])) {
                    $name = basename((string)($_POST['name_dropbox'] ?? ''));
                    if (!BackupArchive::isOurs($name)) throw new RuntimeException('Choose a backup.');
                    (new BackupDropbox(['app_key' => $rdbx['key'], 'refresh_token' => $rdbx['token'], 'folder' => $rdbx['folder']]))->get($name, $zip);
                } else {
                    throw new RuntimeException('Choose a backup.');
                }
                BackupArchive::inspect($zip);
                $dbPath = $dataDir !== null ? $dataDir . '/database/analytics.sqlite'
                    : APP_ROOT . '/database/' . ($exposed ? 'analytics-' . bin2hex(random_bytes(6)) : 'analytics') . '.sqlite';
                $base = ['app_url' => $appUrl, 'timezone' => date_default_timezone_get(), 'secret' => bin2hex(random_bytes(32)), 'trusted_proxy' => $defaultProxy, 'db_path' => $dbPath];
                if ($dataDir !== null) $base['storage_dir'] = $dataDir . '/storage';
                BackupRestore::apply($zip, 'all', $base, APP_ROOT . '/config/config.php');
                file_put_contents(APP_ROOT . '/config/installed.lock', gmdate('c') . " (restored from a backup)\n");
                $done = $restored = true;
                $selfDeleted = @unlink(__FILE__);
                session_destroy();
            } finally {
                @unlink($zip);
            }
        }
    } catch (Throwable $e) {
        $restoreErr = $e->getMessage();
    }
}
if (!empty($rdbx['token']) && empty($done)) {
    try { $rdbxList = CloudBackup::list(new BackupDropbox(['app_key' => $rdbx['key'], 'refresh_token' => $rdbx['token'], 'folder' => $rdbx['folder']])); }
    catch (Throwable $e) { $restoreErr = $e->getMessage(); }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$blocking && !isset($_POST['restore'])) {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['_csrf'] ?? ''))) $errors[] = 'Session expired, try again.';
    foreach ($v as $k => $_) $v[$k] = trim((string)($_POST[$k] ?? ''));
    $pass = (string)($_POST['password'] ?? '');
    if (!preg_match('~^[A-Za-z0-9_.@-]{3,40}$~', $v['username'])) $errors[] = 'Username: 3–40 letters, digits or _ . @ -';
    if (strlen($pass) < 10) $errors[] = 'Password must be at least 10 characters.';
    if ($pass !== ($_POST['password2'] ?? '')) $errors[] = 'Passwords do not match.';
    if (!filter_var($v['app_url'], FILTER_VALIDATE_URL)) $errors[] = 'Enter the full URL of this folder, e.g. https://stats.example.com';
    if (!in_array($v['timezone'], DateTimeZone::listIdentifiers(), true)) $errors[] = 'Choose a valid timezone.';
    if (!in_array($v['trusted_proxy'], ['none', 'cloudflare', 'xff', 'x-real-ip'], true)) $errors[] = 'Invalid proxy setting.';
    if (edition() !== 'full' && empty($_POST['accept'])) $errors[] = 'Please accept the Onsightor Free Licence to install.';

    if (!$errors) {
        // Outside the website when possible; otherwise in database/, under a name nobody can guess.
        $dbPath = $dataDir !== null ? $dataDir . '/database/analytics.sqlite'
            : APP_ROOT . '/database/' . ($exposed ? 'analytics-' . bin2hex(random_bytes(6)) : 'analytics') . '.sqlite';
        $cfg = [
            'app_url' => rtrim($v['app_url'], '/'),
            'timezone' => $v['timezone'],
            'secret' => bin2hex(random_bytes(32)),
            'trusted_proxy' => $v['trusted_proxy'],
            'db_path' => $dbPath,
        ];
        if ($dataDir !== null) $cfg['storage_dir'] = $dataDir . '/storage';
        $php = "<?php\n// Generated by the installer on " . gmdate('c') . "\n// trusted_proxy: none | cloudflare | xff | x-real-ip\nreturn "
            . var_export($cfg, true) . ";\n";
        try {
            $pdo = Db::connect($dbPath);
            Db::migrate($pdo);
            $pdo->prepare('INSERT INTO admin_users(username, password_hash, created_at) VALUES(?,?,?)')
                ->execute([$v['username'], password_hash($pass, PASSWORD_DEFAULT), time()]);
            foreach (['retention_days' => '730', 'backups_keep' => '7', 'lazy_backup' => '1', 'installed_at' => (string)time(),
                      'install_id' => bin2hex(random_bytes(16))] as $k => $val) {
                $pdo->prepare('INSERT OR REPLACE INTO settings(setting_key, setting_value) VALUES(?, ?)')->execute([$k, $val]);
            }
            @chmod($dbPath, 0640);
            file_put_contents(APP_ROOT . '/config/config.php', $php, LOCK_EX);
            @chmod(APP_ROOT . '/config/config.php', 0640);
            file_put_contents(APP_ROOT . '/config/installed.lock', gmdate('c') . "\n");
            $done = true;
            $selfDeleted = @unlink(__FILE__);   // remove the installer itself
            session_destroy();
        } catch (Throwable $e) {
            $errors[] = 'Installation failed: ' . $e->getMessage();
        }
    }
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive, nosnippet, noimageindex"><title>Install · <?= h(app_name()) ?></title><link rel="stylesheet" href="assets/style.css"></head>
<body class="bare"><main class="bare-main wide-form" style="max-width:640px">
<div class="card pad">
  <div class="brand dark"><span class="logo"></span><?= h(app_name()) ?> — installation</div>
  <?php if (!empty($done)): ?>
    <h1><?= !empty($restored) ? 'Restored' : 'Installed' ?></h1>
    <?php if (!empty($restored)): ?><p><strong>Your backup is back in place.</strong> Sign in with the username and password from your old server. Your websites, statistics, settings and automatic backups are as they were.</p><?php endif; ?>
    <p>Your dashboard is ready. <?= !empty($selfDeleted) ? 'The installer has deleted itself.' : 'The installer is locked; delete <code>public/install.php</code> from the server when you can.' ?></p>
    <p><strong>Recommended:</strong> after signing in, open <em>Security</em> and turn on two-factor sign-in.</p>
    <?php if ($dataDir !== null): ?><p><strong>Your data</strong> is kept outside the website, in <code><?= h($dataDir) ?></code>. When you move servers, copy that folder too.</p><?php endif; ?>
    <p><strong>Next:</strong> set up the hourly cron job (see README.md or onsightor.com/docs). Countries work now; the city database downloads by itself.</p>
    <?php if (edition() !== 'full'): ?><p class="sub">Help: the <a href="https://onsightor.com/docs" target="_blank" rel="noopener">install guides</a> and <a href="https://onsightor.com/faq" target="_blank" rel="noopener">FAQ</a> are the only support we offer.</p><?php endif; ?>
    <p><a class="btn primary" href="index.php?p=login">Sign in</a></p>
  <?php else: ?>
    <h2>1. Server check</h2>
    <ul class="checks">
      <?php foreach ($checks as [$label, $ok, $note, $req]): ?>
        <li><span class="<?= $ok ? 'ok' : ($req ? 'bad' : 'sub') ?>"><?= $ok ? '✓' : ($req ? '✗' : '!') ?></span> <?= h($label) ?>
          <?php if ($note): ?><br><span class="sub"><?= h($note) ?></span><?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
    <?php if ($guide): ?>
      <div class="guide<?= $guide['required'] ? ' need' : '' ?>">
        <h3><?= $guide['required'] ? 'Block the private folders (needed)' : 'Optional: hide the app\'s folders too' ?></h3>
        <p>This server runs nginx, which ignores the .htaccess files that protect them. Add this one line to the site's nginx configuration:</p>
        <pre class="copy"><?= h($guide['lines']) ?></pre>
        <ol><?php foreach ($guide['steps'] as $st): ?><li><?= h($st) ?></li><?php endforeach; ?></ol>
        <p class="sub">Step by step for each host: <a href="https://onsightor.com/docs" target="_blank" rel="noopener">onsightor.com/docs</a> (the only support we offer). Simplest alternative: give Onsightor its own subdomain (like stats.example.com) with the <code>public</code> folder as its web root. Then nothing needs to be blocked.</p>
      </div>
    <?php endif; ?>
    <?php if ($blocking): ?>
      <div class="flash err">Fix the items marked ✗, then <a href="install.php">check again</a>.</div>
      <p><a class="btn primary" href="install.php">Check again</a></p>
    <?php else: ?>

      <details class="restore-box"<?= isset($_POST['restore']) || $rdbx ? ' open' : '' ?>>
        <summary><strong>Moving servers? Restore from a backup</strong> instead of starting empty</summary>
        <?php if ($restoreErr): ?><div class="flash err"><?= h($restoreErr) ?></div><?php endif; ?>
        <p class="sub">Your websites, statistics, users and settings come back as they were. Sign in afterwards with your old username and password.</p>
        <h3>Is your backup in Dropbox?</h3>
        <?php $rkey = BackupDropbox::APP_KEY !== '' ? BackupDropbox::APP_KEY : (string)($_SESSION['rdbx_key'] ?? ''); ?>
        <?php if (empty($rdbx['token']) && $rkey === ''): ?>
        <form method="post" class="form"><input type="hidden" name="_csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="restore" value="dbx_key">
          <label>Dropbox app key (the one from your old server)<input name="app_key" autocomplete="off" spellcheck="false"></label>
          <button class="btn" type="submit">Next</button></form>
        <?php elseif (empty($rdbx['token'])): ?>
          <p><a class="btn" href="<?= h(BackupDropbox::pendingLink($rkey)) ?>" target="_blank" rel="noopener noreferrer">Get Dropbox auth code</a> <span class="sub">Sign in, click Allow and copy the code.</span></p>
          <form method="post" class="form"><input type="hidden" name="_csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="restore" value="dbx_code">
            <label>Dropbox auth code<input name="code" placeholder="Paste the code here" required autocomplete="off"></label>
            <label class="check"><input type="checkbox" name="use_folder" value="1" checked> Backups are in the folder named <strong><?= h(CloudBackup::FOLDER) ?></strong></label>
            <label>Sub-folder, if you set one<input name="folder" spellcheck="false"></label>
            <button class="btn primary" type="submit">Connect</button></form>
        <?php else: ?>
          <p class="sub">Dropbox is connected: choose “From your Dropbox” below.</p>
          <form method="post" class="inline"><input type="hidden" name="_csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="restore" value="dbx_reset"><button class="btn sm" type="submit">Use another Dropbox</button></form>
        <?php endif; ?>
        <h3>Choose the backup</h3>
        <form method="post" enctype="multipart/form-data" class="form">
          <input type="hidden" name="_csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="restore" value="go">
          <label class="check"><input type="radio" name="source" value="upload" <?= $rdbxList === null ? 'checked' : '' ?>> Upload the backup file (.zip, up to <?= h((string)ini_get('upload_max_filesize')) ?>)</label>
          <input type="file" name="backup" accept=".zip" aria-label="Backup file">
          <?php if ($serverFiles): ?>
          <label class="check"><input type="radio" name="source" value="server"> A backup already on this server</label>
          <select name="name_server" aria-label="Backup on this server"><?php foreach ($serverFiles as $f): ?><option value="<?= h($f['name']) ?>"><?= h($f['name']) ?> (<?= number_format($f['size'] / 1048576, 1) ?> MB)</option><?php endforeach; ?></select>
          <?php else: ?><p class="sub">Bigger file? Put it in the <code>storage/backups</code> folder and reload this page.</p><?php endif; ?>
          <?php if ($rdbxList !== null): ?>
          <label class="check"><input type="radio" name="source" value="dropbox" checked> From your Dropbox</label>
          <?php if ($rdbxList): ?><select name="name_dropbox" aria-label="Backup in Dropbox"><?php foreach ($rdbxList as $f): ?><option value="<?= h($f['name']) ?>"><?= h(date('j M Y H:i', (int)$f['time'])) ?> · <?= number_format($f['size'] / 1048576, 1) ?> MB · <?= h($f['scope']) ?></option><?php endforeach; ?></select>
          <?php else: ?><p class="sub">No backups found in that Dropbox folder.</p><?php endif; ?>
          <?php endif; ?>
          <label>Dashboard URL<input name="app_url" value="<?= h($v['app_url']) ?>" required></label>
          <?php if (edition() !== 'full'): ?><label class="check"><input type="checkbox" name="accept" value="1"> I accept the <a href="https://onsightor.com/licence" target="_blank" rel="noopener">Onsightor Free Licence</a>.</label><?php endif; ?>
          <button class="btn primary" type="submit">Restore</button>
        </form>
      </details>
      <h2>2. Administrator &amp; settings</h2>
      <?php foreach ($errors as $e): ?><div class="flash err"><?= h($e) ?></div><?php endforeach; ?>
      <form method="post" class="form">
        <input type="hidden" name="_csrf" value="<?= h($_SESSION['csrf']) ?>">
        <div class="row">
          <label>Username<input name="username" value="<?= h($v['username']) ?>" required></label>
        </div>
        <div class="row">
          <label>Password (10+ characters)<input type="password" name="password" minlength="10" autocomplete="new-password" required></label>
          <label>Repeat password<input type="password" name="password2" minlength="10" autocomplete="new-password" required></label>
        </div>
        <label>Dashboard URL <span class="sub">(where index.php is served — the tracker and API live here too)</span><input name="app_url" value="<?= h($v['app_url']) ?>" required></label>
        <div class="row">
          <label>Your timezone<select name="timezone"><?php foreach (DateTimeZone::listIdentifiers() as $tz): ?><option <?= $tz === $v['timezone'] ? 'selected' : '' ?>><?= h($tz) ?></option><?php endforeach; ?></select></label>
          <label>Real visitor IP comes from
            <select name="trusted_proxy">
              <?php foreach (['none' => 'Direct connection (no proxy)', 'cloudflare' => 'Cloudflare (CF-Connecting-IP)', 'x-real-ip' => 'Reverse proxy (X-Real-IP)', 'xff' => 'Reverse proxy (X-Forwarded-For)'] as $k => $l): ?>
                <option value="<?= $k ?>" <?= $v['trusted_proxy'] === $k ? 'selected' : '' ?>><?= h($l) ?></option>
              <?php endforeach; ?>
            </select></label>
        </div>
        <p class="sub">Only choose a proxy option if your site really is behind it — otherwise visitors could fake their IP.</p>
        <p class="sub">Twice a day this install tells onsightor.com it exists: a random ID, the version, the edition, this dashboard's domain, how many websites it tracks and which premium features are on. Never visitor data, IP addresses or your websites' names.</p>
        <?php if (edition() !== 'full'): ?>
        <label class="check"><input type="checkbox" name="accept" value="1" required> I accept the <a href="https://onsightor.com/licence" target="_blank" rel="noopener">Onsightor Free Licence</a> (also in the <code>LICENSE</code> file): free only for websites I own and run myself, up to 5; no changes, hosting for others, reselling, sharing or publishing. Breaking it can get my installation and all my domains banned.</label>
        <?php endif; ?>
        <button class="btn primary" type="submit">Install</button>
      </form>
    <?php endif; ?>
  <?php endif; ?>
</div>
</main></body></html>
