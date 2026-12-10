<?php
declare(strict_types=1);

/**
 * Put a backup back. Two choices:
 *   all       = database, settings, Search Console key and session recordings (whatever the backup holds)
 *   essential = database and settings only (database, config, Search Console key)
 * Nothing from a backup is ever run: settings come from config.json and are written back as data, paths that
 * belong to this server (database and storage folders, address, edition) are kept from the current setup.
 */
final class BackupRestore
{
    /** Config keys that describe this server, not the data: never taken from a backup. */
    private const LOCAL_KEYS = ['db_path', 'storage_dir', 'app_url', 'edition', 'demo'];

    /** Restore in a running install. Takes a safety copy first, so the restore can be undone. Returns the safety copy's name. */
    public static function inPlace(string $zip, string $mode): string
    {
        $m = BackupArchive::inspect($zip);
        $safety = self::safetyCopy();
        self::apply($zip, $mode, config(), APP_ROOT . '/config/config.php');
        app_log('restore: ' . basename($zip) . ' (' . $mode . ', made ' . ($m['created'] ?? '?') . '); safety copy ' . $safety);
        return $safety;
    }

    /** Full backup of how things are now, kept in storage/backups as before-restore-….zip (the last 3). */
    public static function safetyCopy(): string
    {
        $tmp = BackupArchive::create('everything');
        $dir = storage_dir('backups');
        $name = 'before-restore-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.zip';
        $moved = @rename($tmp, $dir . '/' . $name);
        BackupArchive::discard($tmp);
        if (!$moved) { throw new RuntimeException('Could not keep a safety copy, so nothing was restored. Check free disk space.'); }
        $old = glob($dir . '/before-restore-*.zip') ?: [];
        rsort($old);
        foreach (array_slice($old, 3) as $f) @unlink($f);
        return $name;
    }

    /** Safety copies and backups placed in storage/backups by hand, newest first. */
    public static function localFiles(?string $dir = null): array
    {
        $dir ??= storage_dir('backups');
        $out = [];
        foreach (array_merge(glob($dir . '/onsightor-backup-*.zip') ?: [], glob($dir . '/before-restore-*.zip') ?: []) as $f) {
            $out[] = ['name' => basename($f), 'size' => (int)filesize($f), 'time' => (int)filemtime($f), 'path' => $f];
        }
        usort($out, fn($a, $b) => $b['time'] <=> $a['time']);
        return $out;
    }

    /**
     * The restore itself, also used by the installer on a new server.
     * @param array $baseCfg the current settings (or, in the installer, the ones it is about to write)
     */
    public static function apply(string $zip, string $mode, array $baseCfg, string $configPath): void
    {
        $mode = $mode === 'all' ? 'all' : 'essential';
        BackupArchive::inspect($zip);
        $work = BackupArchive::tmpDir() . '/restore-' . bin2hex(random_bytes(4));
        try {
            $files = BackupArchive::extract($zip, $work);
            $newDb = $files['database/analytics.sqlite'] ?? null;
            if (!$newDb) throw new RuntimeException('The backup has no database.');
            self::checkDatabase($newDb);

            // Settings: merge the backup's with this server's paths, write as plain data.
            $cfg = $baseCfg;
            if (isset($files['config/config.json'])) {
                $b = json_decode((string)file_get_contents($files['config/config.json']), true);
                if (is_array($b)) foreach ($b as $k => $v) {
                    if (is_string($k) && !in_array($k, self::LOCAL_KEYS, true) && preg_match('~^[a-z0-9_]{1,40}$~', $k) && (is_scalar($v) || $v === null)) $cfg[$k] = $v;
                }
            }
            $dbPath = (string)$cfg['db_path'];

            // Database: close ours, move the restored copy into place, drop the old write-ahead log.
            Db::close();
            if (!is_dir(dirname($dbPath))) @mkdir(dirname($dbPath), 0750, true);
            $stage = $dbPath . '.restore';
            if (!@copy($newDb, $stage)) throw new RuntimeException('Cannot write next to the database (folder permissions or disk space).');
            foreach (['-wal', '-shm'] as $sfx) if (is_file($dbPath . $sfx)) @unlink($dbPath . $sfx);
            if (!@rename($stage, $dbPath)) { @unlink($stage); throw new RuntimeException('Cannot replace the database file.'); }
            @chmod($dbPath, 0640);

            $php = "<?php\n// Restored from a backup on " . gmdate('c') . "\n// trusted_proxy: none | cloudflare | xff | x-real-ip\nreturn " . var_export($cfg, true) . ";\n";
            if (file_put_contents($configPath, $php, LOCK_EX) === false) throw new RuntimeException('Cannot write config/config.php (folder permissions).');
            @chmod($configPath, 0640);
            if (function_exists('opcache_invalidate')) @opcache_invalidate($configPath, true);

            $pdo = Db::connect($dbPath);
            if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() < Db::SCHEMA_VERSION) Db::migrate($pdo);
            Db::set($pdo);

            // Search Console key: checked like an uploaded one.
            if (isset($files['config/gsc-service-account.json'])) {
                try { Gsc::saveKey((string)file_get_contents($files['config/gsc-service-account.json'])); } catch (Throwable $e) { app_log('restore: Search Console key skipped: ' . $e->getMessage()); }
            }

            // Recordings from older backups (made before 1.9.54): numbered website folders and .rec files only.
            if ($mode === 'all') {
                $storeRoot = rtrim((string)($cfg['storage_dir'] ?? APP_ROOT . '/storage'), '/');
                $recRoot = $storeRoot . '/recordings';
                foreach ($files as $name => $path) {
                    if (!preg_match('~^recordings/(\d+)/([A-Za-z0-9_.-]+\.rec)$~', $name, $mm)) continue;
                    if (!is_dir($recRoot . '/' . $mm[1])) @mkdir($recRoot . '/' . $mm[1], 0750, true);
                    @rename($path, $recRoot . '/' . $mm[1] . '/' . $mm[2]);
                }
            }
        } finally {
            BackupArchive::rmTree($work);
        }
    }

    /** A real, readable Onsightor database, not just any file called analytics.sqlite. */
    public static function checkDatabase(string $path): void
    {
        try {
            $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $ok = (string)$pdo->query('PRAGMA quick_check')->fetchColumn();
            $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
            $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
            $pdo = null;
        } catch (Throwable $e) {
            throw new RuntimeException('The database in this backup cannot be read: ' . $e->getMessage());
        }
        if ($ok !== 'ok') throw new RuntimeException('The database in this backup is damaged (' . $ok . ').');
        foreach (['settings', 'websites', 'admin_users', 'events'] as $t) if (!in_array($t, $tables, true)) throw new RuntimeException('This backup\'s database is not an Onsightor database.');
        if ($v > Db::SCHEMA_VERSION) throw new RuntimeException('This backup comes from a newer version. Update first, then restore.');
    }
}
