<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_VERSION', '1.0.30');

// Never show PHP errors to visitors; they go to storage/logs/php-errors.log
if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}
ini_set('expose_php', '0');

if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    exit('PHP 8.2 or newer is required.');
}

function config(?string $key = null, mixed $default = null): mixed
{
    static $cfg = null;
    if ($cfg === null) {
        $file = APP_ROOT . '/config/config.php';
        $cfg = is_file($file) ? require $file : [];
    }
    return $key === null ? $cfg : ($cfg[$key] ?? $default);
}

/**
 * Folder for backups, logs, sign-in sessions, recordings, favicons and update backups. Usually storage/ inside the
 * app; the installer moves it (with the database) outside the website when the app folder is reachable from the web.
 */
function storage_dir(string $sub = ''): string
{
    $d = rtrim((string)config('storage_dir', APP_ROOT . '/storage'), '/');
    return $sub === '' ? $d : $d . '/' . ltrim($sub, '/');
}

if (PHP_SAPI !== 'cli') ini_set('error_log', storage_dir('logs/php-errors.log'));

/** Product name shown in the dashboard (config 'app_name'). */
function app_name(): string { return (string)config('app_name', 'Onsightor'); }

/** Public demo: anyone can look, nobody can change anything (config 'demo' => true). */
function is_demo(): bool { return (bool)config('demo', false); }

/** The public demo's start page (no query string) is the one page of this app that search engines may index. */
function demo_indexable(): bool
{
    if (!is_demo() || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || (string)($_SERVER['QUERY_STRING'] ?? '') !== '') return false;
    $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    return (bool)preg_match('~/(index\.php)?$~', $path);
}

/** Premium features (session recordings, Search Console). Off in the free edition (config 'edition' => 'free'). */
/** 'full' = a private copy (no limits, never reports), 'free' or 'premium' = an Onsightor build. Free builds default to 'free'. */
function edition(): string { return (string)config('edition', 'free'); }
function has_premium(): bool { return edition() !== 'free'; }

function is_installed(): bool
{
    return is_file(APP_ROOT . '/config/installed.lock') && is_file(APP_ROOT . '/config/config.php');
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function app_log(string $msg): void
{
    if (!is_dir(storage_dir('logs'))) @mkdir(storage_dir('logs'), 0750, true);
    @file_put_contents(storage_dir('logs/app.log'), gmdate('c') . ' ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/Geo/Mmdb.php';
require_once __DIR__ . '/Geo/Geo.php';
require_once __DIR__ . '/Tracking/UserAgent.php';
require_once __DIR__ . '/Tracking/Sources.php';
require_once __DIR__ . '/Tracking/MetaNet.php';
require_once __DIR__ . '/Tracking/Request.php';
require_once __DIR__ . '/Tracking/Collector.php';
require_once __DIR__ . '/Analytics/Range.php';
require_once __DIR__ . '/Analytics/Stats.php';
require_once __DIR__ . '/Analytics/SearchStats.php';
require_once __DIR__ . '/Analytics/Aggregator.php';
require_once __DIR__ . '/Favicons.php';
require_once __DIR__ . '/Recordings.php';
require_once __DIR__ . '/Gsc.php';
require_once __DIR__ . '/Ping.php';
require_once __DIR__ . '/Cloudflare.php';
require_once __DIR__ . '/Relay.php';
require_once __DIR__ . '/ReadKeys.php';
require_once __DIR__ . '/UpdateCheck.php';
require_once __DIR__ . '/Announcements.php';
require_once __DIR__ . '/ServerGuide.php';
require_once __DIR__ . '/Goals.php';
require_once __DIR__ . '/Annotations.php';
require_once __DIR__ . '/GeoUpdate.php';
require_once __DIR__ . '/Alerts.php';
require_once __DIR__ . '/Totp.php';
require_once __DIR__ . '/Security.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/Updater.php';
require_once __DIR__ . '/Sites.php';
require_once __DIR__ . '/Maintenance.php';
require_once __DIR__ . '/Backup/Http.php';
require_once __DIR__ . '/Backup/Archive.php';
require_once __DIR__ . '/Backup/Dropbox.php';
require_once __DIR__ . '/Backup/S3.php';
require_once __DIR__ . '/Backup/Ftp.php';
require_once __DIR__ . '/Backup/CloudBackup.php';
require_once __DIR__ . '/Backup/Restore.php';
require_once __DIR__ . '/View.php';

set_exception_handler(function (Throwable $e) {
    app_log(get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) http_response_code(500);
    echo PHP_SAPI === 'cli' ? $e . "\n" : 'An internal error occurred. Details were written to storage/logs/app.log.';
});
