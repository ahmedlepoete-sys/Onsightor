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

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$blocking) {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['_csrf'] ?? ''))) $errors[] = 'Session expired, try again.';
    foreach ($v as $k => $_) $v[$k] = trim((string)($_POST[$k] ?? ''));
    $pass = (string)($_POST['password'] ?? '');
    if (!preg_match('~^[A-Za-z0-9_.@-]{3,40}$~', $v['username'])) $errors[] = 'Username: 3–40 letters, digits or _ . @ -';
    if (strlen($pass) < 10) $errors[] = 'Password must be at least 10 characters.';
    if ($pass !== ($_POST['password2'] ?? '')) $errors[] = 'Passwords do not match.';
    if (!filter_var($v['app_url'], FILTER_VALIDATE_URL)) $errors[] = 'Enter the full URL of this folder, e.g. https://stats.example.com';
    if (!in_array($v['timezone'], DateTimeZone::listIdentifiers(), true)) $errors[] = 'Choose a valid timezone.';
    if (!in_array($v['trusted_proxy'], ['none', 'cloudflare', 'xff', 'x-real-ip'], true)) $errors[] = 'Invalid proxy setting.';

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
    <h1>Installed</h1>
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
        <p class="sub">Once a week this install tells onsightor.com it exists: a random ID, the version, the edition, this dashboard's domain, how many websites it tracks and which premium features are on. Never visitor data, IP addresses or your websites' names.</p>
        <button class="btn primary" type="submit">Install</button>
      </form>
    <?php endif; ?>
  <?php endif; ?>
</div>
</main></body></html>
