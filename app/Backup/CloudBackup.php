<?php
declare(strict_types=1);

/**
 * Automatic backups to Dropbox, S3-compatible storage or an FTP/FTPS/SFTP server. Free in every edition.
 * Settings live in the database (setting "cloud_backup"); passwords and tokens are sealed with the install's
 * secret key, so they are not readable in a copy of the database alone.
 */
final class CloudBackup
{
    public const DESTS = ['dropbox' => 'Dropbox', 's3' => 'S3-compatible storage', 'ftp' => 'FTP, FTPS or SFTP server'];
    /** Folder created at the destination when "Put backups in a folder named Onsightor Backups" is on. */
    public const FOLDER = 'Onsightor Backups';
    private const SECRET_FIELDS = ['refresh_token', 'secret_key', 'password'];

    public static function defaults(): array
    {
        return [
            'dest' => '', 'scope' => 'essentials', 'exclude' => [], 'schedule' => 'daily', 'keep' => 14, 'use_folder' => true,
            'dropbox' => ['app_key' => '', 'refresh_token' => '', 'folder' => ''],
            's3' => ['endpoint' => '', 'region' => '', 'bucket' => '', 'access_key' => '', 'secret_key' => '', 'folder' => '', 'path_style' => true],
            'ftp' => ['protocol' => 'sftp', 'host' => '', 'port' => '', 'user' => '', 'password' => '', 'folder' => '', 'host_md5' => '', 'host_key' => ''],
        ];
    }

    // ------------------------------------------------------------------ settings

    private static function key(): ?string
    {
        $s = (string)config('secret', '');
        return $s === '' || !function_exists('sodium_crypto_secretbox') ? null : hash('sha256', 'cloud-backup|' . $s, true);
    }

    public static function seal(string $v): string
    {
        $k = self::key();
        if ($v === '' || !$k) return $v;
        $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'enc1:' . base64_encode($n . sodium_crypto_secretbox($v, $n, $k));
    }

    public static function unseal(string $v): string
    {
        if (!str_starts_with($v, 'enc1:')) return $v;
        $k = self::key();
        $raw = base64_decode(substr($v, 5), true);
        if (!$k || $raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return '';
        $out = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $k);
        return $out === false ? '' : $out;   // another install's secret: the person connects again
    }

    /** Settings with secrets readable. */
    public static function settings(): array
    {
        $s = json_decode((string)Db::setting('cloud_backup', ''), true);
        $d = self::defaults();
        if (!is_array($s)) return $d;
        if (!array_key_exists('use_folder', $s)) $s['use_folder'] = false;   // saved before 1.9.52: backups stay where they were
        foreach (['dropbox', 's3', 'ftp'] as $t) {
            $s[$t] = array_intersect_key(($s[$t] ?? []) + $d[$t], $d[$t]);
            foreach (self::SECRET_FIELDS as $f) if (isset($s[$t][$f])) $s[$t][$f] = self::unseal((string)$s[$t][$f]);
        }
        return array_intersect_key($s + $d, $d);
    }

    public static function save(array $s): void
    {
        foreach (['dropbox', 's3', 'ftp'] as $t) foreach (self::SECRET_FIELDS as $f) if (isset($s[$t][$f])) $s[$t][$f] = self::seal((string)$s[$t][$f]);
        Db::setSetting('cloud_backup', json_encode($s, JSON_UNESCAPED_SLASHES));
    }

    /** Apply the settings form. Empty secret fields keep the saved secret. */
    public static function fromForm(array $post): array
    {
        $s = self::settings();
        $s['dest'] = array_key_exists((string)($post['dest'] ?? ''), self::DESTS) ? (string)$post['dest'] : '';
        $s['scope'] = in_array($post['scope'] ?? '', ['essentials', 'everything', 'custom'], true) ? (string)$post['scope'] : 'essentials';
        $s['exclude'] = array_values(array_intersect(array_keys(BackupArchive::OPTIONAL), (array)($post['exclude'] ?? [])));
        $s['schedule'] = in_array($post['schedule'] ?? '', ['off', 'hourly', 'daily', 'weekly'], true) ? (string)$post['schedule'] : 'daily';
        $s['keep'] = max(1, min(365, (int)($post['keep'] ?? 14)));
        $s['use_folder'] = !empty($post['use_folder']);
        $in = (array)($post[$s['dest']] ?? []);
        if ($s['dest'] === 's3') {
            foreach (['endpoint', 'region', 'bucket', 'access_key', 'folder'] as $f) $s['s3'][$f] = trim((string)($in[$f] ?? ''));
            if (trim((string)($in['secret_key'] ?? '')) !== '') $s['s3']['secret_key'] = trim((string)$in['secret_key']);
            $s['s3']['path_style'] = !empty($in['path_style']);
        } elseif ($s['dest'] === 'ftp') {
            if (trim((string)($in['host'] ?? '')) !== $s['ftp']['host']) $s['ftp']['host_key'] = '';   // another server: learn its key again
            foreach (['host', 'user', 'folder', 'host_md5'] as $f) $s['ftp'][$f] = trim((string)($in[$f] ?? ''));
            $s['ftp']['protocol'] = in_array($in['protocol'] ?? '', ['ftp', 'ftps', 'sftp'], true) ? (string)$in['protocol'] : 'sftp';
            $s['ftp']['port'] = ($p = (int)($in['port'] ?? 0)) > 0 && $p < 65536 ? (string)$p : '';
            if ((string)($in['password'] ?? '') !== '') $s['ftp']['password'] = (string)$in['password'];
        } elseif ($s['dest'] === 'dropbox') {
            $s['dropbox']['folder'] = trim((string)($in['folder'] ?? ''));
            if (isset($in['app_key'])) $s['dropbox']['app_key'] = trim((string)$in['app_key']);
        }
        return $s;
    }

    public static function destination(?array $s = null): BackupDropbox|BackupS3|BackupFtp
    {
        $s ??= self::settings();
        return match ($s['dest']) {
            'dropbox' => new BackupDropbox(self::withFolder($s, 'dropbox')),
            's3' => new BackupS3(self::withFolder($s, 's3')),
            'ftp' => new BackupFtp(self::withFolder($s, 'ftp')),
            default => throw new RuntimeException('Choose where backups go first.'),
        };
    }

    /** A destination's settings with "Onsightor Backups" put in front of its folder when that option is on. */
    public static function withFolder(array $s, string $dest): array
    {
        $c = $s[$dest];
        $sub = trim((string)($c['folder'] ?? ''), '/ ');
        if (!empty($s['use_folder'])) $c['folder'] = self::FOLDER . ($sub !== '' ? '/' . $sub : '');
        return $c;
    }

    /** Where backups land, in words: "Dropbox: Apps/…/Onsightor Backups". */
    public static function place(?array $s = null): string
    {
        $s ??= self::settings();
        if ($s['dest'] === '') return '';
        $f = trim((string)self::withFolder($s, $s['dest'])['folder'], '/');
        return match ($s['dest']) {
            'dropbox' => 'Dropbox, in Apps › (app name)' . ($f !== '' ? ' › ' . str_replace('/', ' › ', $f) : ''),
            's3' => 'bucket ' . $s['s3']['bucket'] . ($f !== '' ? ', folder ' . $f : ''),
            'ftp' => $s['ftp']['host'] . ($f !== '' ? ', folder ' . $f : ', login folder'),
        };
    }

    /** Remember an SFTP server's key seen on first contact. */
    public static function remember(BackupDropbox|BackupS3|BackupFtp $dest, array $s): void
    {
        if ($dest instanceof BackupFtp && $dest->learnedKey && $s['ftp']['host_key'] === '') { $s['ftp']['host_key'] = $dest->learnedKey; self::save($s); }
    }

    public static function ready(?array $s = null): bool
    {
        $s ??= self::settings();
        return match ($s['dest']) {
            'dropbox' => $s['dropbox']['refresh_token'] !== '',
            's3' => $s['s3']['endpoint'] !== '' && $s['s3']['bucket'] !== '' && $s['s3']['access_key'] !== '' && $s['s3']['secret_key'] !== '',
            'ftp' => $s['ftp']['host'] !== '' && $s['ftp']['user'] !== '',
            default => false,
        };
    }

    /** Short name of the destination, for messages: "Dropbox", "bucket my-bucket", "SFTP backup.example.com". */
    public static function label(?array $s = null): string
    {
        $s ??= self::settings();
        return match ($s['dest']) {
            'dropbox' => 'Dropbox',
            's3' => 'bucket ' . $s['s3']['bucket'],
            'ftp' => strtoupper($s['ftp']['protocol']) . ' ' . $s['ftp']['host'],
            default => 'nowhere yet',
        };
    }

    public static function status(): array
    {
        $j = json_decode((string)Db::setting('cloud_backup_status', ''), true);
        return is_array($j) ? $j : [];
    }

    // ------------------------------------------------------------------ running

    public static function due(?int $now = null): bool
    {
        $now ??= time();
        $s = self::settings();
        if ($s['schedule'] === 'off' || !self::ready($s) || is_demo()) return false;
        $st = self::status();
        $last = (int)($st['tried'] ?? 0);
        $every = match ($s['schedule']) { 'hourly' => 3600, 'weekly' => 7 * 86400, default => 86400 };
        // A little early, so the hourly cron job never skips a turn; a failed run is retried after 6 h (hourly: next hour).
        $wait = !empty($st['ok']) || !$last ? $every - min(1800, intdiv($every, 6)) : min(6 * 3600, $every - 600);
        return $now - $last >= $wait;
    }

    /** Run after the page is sent (PHP-FPM), when cron is not set up. */
    public static function lazy(): void
    {
        if (!function_exists('fastcgi_finish_request') || !self::due()) return;
        $st = self::status();
        $st['tried'] = time();
        Db::setSetting('cloud_backup_status', json_encode($st));   // no second run from a parallel page load
        register_shutdown_function(function () {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            ignore_user_abort(true);
            @set_time_limit(0);
            try { self::run(); } catch (Throwable $e) { app_log('cloud backup: ' . $e->getMessage()); }
        });
    }

    /** Make a backup, send it, remove the oldest beyond "keep". Returns a line for the log. */
    public static function run(bool $manual = false): string
    {
        $s = self::settings();
        $lockFile = storage_dir('backups/cloud.lock');
        if (!is_dir(dirname($lockFile))) @mkdir(dirname($lockFile), 0750, true);
        $lock = fopen($lockFile, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return 'cloud backup: already running';
        $zip = null;
        $status = ['tried' => time(), 'ok' => false, 'dest' => $s['dest']];
        try {
            $dest = self::destination($s);
            $zip = BackupArchive::create($s['scope'], $s['exclude']);
            $name = basename($zip);
            $dest->put($zip, $name);
            $status = ['ok' => true, 'name' => $name, 'size' => filesize($zip)] + $status;
            self::remember($dest, $s);
            $removed = self::prune($dest, (int)$s['keep']);
            $msg = 'cloud backup: ' . $name . ' sent to ' . self::label($s) . ($removed ? ", $removed old one(s) removed" : '');
            $status['msg'] = '';
            $status['last_ok'] = time();
        } catch (Throwable $e) {
            $status['msg'] = $e->getMessage();
            $status['last_ok'] = (int)(self::status()['last_ok'] ?? 0);
            $msg = 'cloud backup failed: ' . $e->getMessage();
            app_log($msg);
            if (!$manual) { try { if (Alerts::configured()) Alerts::send('⚠️ <b>Backup failed</b>' . "\n" . htmlspecialchars($e->getMessage(), ENT_QUOTES)); } catch (Throwable) {} }
        } finally {
            if ($zip) BackupArchive::discard($zip);
            Db::setSetting('cloud_backup_status', json_encode($status, JSON_UNESCAPED_SLASHES));
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        if (!$status['ok'] && $manual) throw new RuntimeException($status['msg']);
        return $msg;
    }

    /** Newest first. Only files this app made (by name) are listed or removed. */
    public static function list(BackupDropbox|BackupS3|BackupFtp|null $dest = null): array
    {
        $dest ??= self::destination();
        $out = [];
        foreach ($dest->list() as $f) {
            $f['time'] = BackupArchive::timeOf($f['name']);
            $f['scope'] = preg_match('~-(essentials|everything|custom)\.zip$~', $f['name'], $m) ? $m[1] : '';
            $out[] = $f;
        }
        usort($out, fn($a, $b) => strcmp($b['name'], $a['name']));
        return $out;
    }

    public static function prune(BackupDropbox|BackupS3|BackupFtp $dest, int $keep): int
    {
        $n = 0;
        foreach (array_slice(self::list($dest), max(1, $keep)) as $old) {
            try { $dest->delete($old['name']); $n++; } catch (Throwable $e) { app_log('cloud backup prune: ' . $e->getMessage()); }
        }
        return $n;
    }
}
