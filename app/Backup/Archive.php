<?php
declare(strict_types=1);

/**
 * One backup = one zip:
 *   manifest.json              what is inside, app version, when
 *   database/analytics.sqlite  a consistent snapshot (VACUUM INTO), never a plain copy of the live file
 *   config/config.json         the settings from config/config.php, as data (a restore never runs PHP from a backup)
 *   config/gsc-service-account.json   the Search Console key, when there is one
 *   folder/<path>              "Everything": the rest of the Onsightor folder (app code and config files).
 * Never included: city/country databases, cached icons, logs, session recordings, local backup copies,
 * update rollback copies, sign-in sessions and the live database file (the snapshot above replaces it).
 * Older backups may hold recordings/<site>/<file>.rec; a restore still puts those back.
 */
final class BackupArchive
{
    /** Parts a person can leave out of "everything". The database is always included. */
    public const OPTIONAL = [
        'settings' => 'the settings (config/config.php)',
        'search_console' => 'the Search Console key (config/gsc-service-account.json)',
        'code' => 'the app’s code',
    ];
    public const FORMAT = 1;

    public static function tmpDir(): string
    {
        $d = storage_dir('backups/tmp');
        if (!is_dir($d)) @mkdir($d, 0750, true);
        if (is_dir($d) && is_writable($d)) return $d;
        // The installer on a new server, when data lives outside the app: use the system's temporary folder.
        $d = rtrim(sys_get_temp_dir(), '/') . '/onsightor-' . substr(hash('sha256', APP_ROOT), 0, 12);
        if (!is_dir($d)) @mkdir($d, 0700, true);
        return $d;
    }

    /** Which parts a scope covers: essentials | everything | custom (everything minus $exclude). */
    public static function parts(string $scope, array $exclude = []): array
    {
        $all = ['database', 'settings', 'search_console', 'code'];
        if ($scope === 'essentials') return ['database', 'settings', 'search_console'];
        if ($scope === 'custom') return array_values(array_filter($all, fn($p) => $p === 'database' || !in_array($p, $exclude, true)));
        return $all;
    }

    public static function fileName(string $scope, ?int $now = null): string
    {
        return 'onsightor-backup-' . gmdate('Ymd-His', $now ?? time()) . '-' . $scope . '.zip';
    }

    /** True for names this app writes, so listing and pruning never touch other files at the destination. */
    public static function isOurs(string $name): bool
    {
        return (bool)preg_match('~^onsightor-backup-\d{8}-\d{6}-(essentials|everything|custom)\.zip$~', $name);
    }

    /** Time a backup was made, read from its name. */
    public static function timeOf(string $name): ?int
    {
        if (!preg_match('~^onsightor-backup-(\d{8})-(\d{6})-~', $name, $m)) return null;
        $t = DateTimeImmutable::createFromFormat('YmdHis', $m[1] . $m[2], new DateTimeZone('UTC'));
        return $t ? $t->getTimestamp() : null;
    }

    /** Build a backup zip in the temporary folder and return its path. */
    public static function create(string $scope = 'essentials', array $exclude = []): string
    {
        if (!class_exists('ZipArchive')) throw new RuntimeException('The PHP zip extension is not enabled: it is needed to make backups.');
        $scope = in_array($scope, ['essentials', 'everything', 'custom'], true) ? $scope : 'essentials';
        $parts = self::parts($scope, $exclude);
        self::cleanTmp();
        // Each backup in its own folder: two made in the same second never overwrite each other.
        $dir = self::tmpDir() . '/b-' . bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0750, true)) throw new RuntimeException('Cannot write to the backups folder (permissions or disk space).');
        $zipPath = $dir . '/' . self::fileName($scope);
        $dbCopy = $dir . '/db-' . bin2hex(random_bytes(4)) . '.sqlite';
        Db::get()->prepare('VACUUM INTO ?')->execute([$dbCopy]);
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { @unlink($dbCopy); @rmdir($dir); throw new RuntimeException('Cannot create the backup file.'); }
        $included = ['database'];
        $zip->addFile($dbCopy, 'database/analytics.sqlite');
        if (in_array('settings', $parts, true)) {
            $cfg = config();
            $zip->addFromString('config/config.json', json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $included[] = 'settings';
        }
        if (in_array('search_console', $parts, true) && is_file(APP_ROOT . '/config/gsc-service-account.json')) {
            $zip->addFile(APP_ROOT . '/config/gsc-service-account.json', 'config/gsc-service-account.json');
            $included[] = 'search_console';
        }
        if ($scope !== 'essentials') {
            foreach (self::folderFiles() as [$path, $entry, $part]) {
                if (!in_array($part, $parts, true)) continue;
                $zip->addFile($path, $entry);
                if (!in_array($part, $included, true)) $included[] = $part;
            }
        }
        $zip->addFromString('manifest.json', json_encode([
            'format' => self::FORMAT, 'app' => 'onsightor', 'version' => APP_VERSION, 'edition' => edition(),
            'created' => gmdate('c'), 'scope' => $scope, 'parts' => $included,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $ok = $zip->close();
        @unlink($dbCopy);
        if (!$ok) { self::discard($zipPath); throw new RuntimeException('Could not write the backup file (disk full?).'); }
        return $zipPath;
    }

    /** Remove a zip made by create() and its folder. */
    public static function discard(string $zipPath): void
    {
        @unlink($zipPath);
        if (str_starts_with(basename(dirname($zipPath)), 'b-')) @rmdir(dirname($zipPath));
    }

    /**
     * Every file of the Onsightor folder (and of the storage folder, if it lives outside), with the part it
     * belongs to. @return list<array{0:string,1:string,2:string}> [path on disk, entry in the zip, part]
     */
    public static function folderFiles(): array
    {
        $root = rtrim(str_replace('\\', '/', (string)realpath(APP_ROOT)), '/');
        $storage = rtrim(str_replace('\\', '/', (string)(realpath(storage_dir()) ?: storage_dir())), '/');
        $db = str_replace('\\', '/', (string)(realpath((string)config('db_path', '')) ?: config('db_path', '')));
        $out = [];
        $walk = function (string $base, string $prefix) use (&$out, $db, $storage, $root) {
            if (!is_dir($base)) return;
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isLink() || !$f->isFile() || !$f->isReadable()) continue;
                $path = str_replace('\\', '/', $f->getPathname());
                if ($db !== '' && ($path === $db || str_starts_with($path, $db . '-') || $path === $db . '.restore')) continue;
                // storage files are named by their place in storage, wherever storage lives
                if (str_starts_with($path, $storage . '/')) $rel = 'storage/' . substr($path, strlen($storage) + 1);
                elseif ($prefix === '' && str_starts_with($path, $root . '/')) $rel = substr($path, strlen($root) + 1);
                else continue;
                if ($prefix === '' && str_starts_with($rel, 'storage/') && $storage !== $root . '/storage') continue;   // an unused storage folder inside the app
                $part = self::partOf($rel);
                if ($part !== null) $out[$rel] = [$path, 'folder/' . $rel, $part];
            }
        };
        $walk($root, '');
        if (!str_starts_with($storage . '/', $root . '/')) $walk($storage, 'storage');
        ksort($out);
        return array_values($out);
    }

    /** Which part a file of the folder belongs to, or null when it is never backed up this way. */
    public static function partOf(string $rel): ?string
    {
        // Never: local copies, rollbacks, sign-ins, recordings, logs, cached icons, city/country databases.
        if (preg_match('~^storage/(backups|updates|sessions|recordings|logs|favicons)/~', $rel)) return null;
        if (str_ends_with($rel, '.mmdb') || str_ends_with($rel, '.mmdb.gz')) return null;
        if (preg_match('~^database/.*\.sqlite(-wal|-shm|-journal|\.restore)?$~', $rel)) return null;  // the snapshot is in database/
        if ($rel === 'config/config.php') return 'settings';
        if ($rel === 'config/gsc-service-account.json') return null;   // in config/
        if (preg_match('~(^|/)\.git/~', $rel)) return null;
        return 'code';
    }

    /** Read and check a backup's manifest. Throws a readable message when it is not a usable backup. */
    public static function inspect(string $zipPath): array
    {
        if (!class_exists('ZipArchive')) throw new RuntimeException('The PHP zip extension is not enabled: it is needed to read backups.');
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) throw new RuntimeException('This file is not a backup zip.');
        $m = json_decode((string)$zip->getFromName('manifest.json'), true);
        $hasDb = $zip->locateName('database/analytics.sqlite') !== false;
        $zip->close();
        if (!is_array($m) || ($m['app'] ?? '') !== 'onsightor' || !$hasDb) throw new RuntimeException('This is not an Onsightor backup (manifest or database missing).');
        if ((int)($m['format'] ?? 0) > self::FORMAT) throw new RuntimeException('This backup comes from a newer version (' . ($m['version'] ?? '?') . '). Update first, then restore.');
        return $m;
    }

    /**
     * Extract only the entries a backup may contain into $dir. Anything else (other paths, "..", PHP files)
     * is ignored, so a tampered zip cannot write outside $dir or plant code.
     * @return array<string,string> entry name => extracted path
     */
    public static function extract(string $zipPath, string $dir): array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) throw new RuntimeException('Cannot open the backup.');
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (!preg_match('~^(manifest\.json|database/analytics\.sqlite|config/config\.json|config/gsc-service-account\.json|recordings/\d{1,9}/[A-Za-z0-9_.-]{1,120}\.rec)$~', $name)) continue;
            $target = $dir . '/' . $name;
            if (!is_dir(dirname($target))) @mkdir(dirname($target), 0750, true);
            $in = $zip->getStream($name);
            $fh = fopen($target, 'wb');
            if (!$in || !$fh) { $zip->close(); throw new RuntimeException('Cannot extract ' . $name); }
            stream_copy_to_stream($in, $fh);
            fclose($in); fclose($fh);
            $out[$name] = $target;
        }
        $zip->close();
        return $out;
    }

    /** Remove leftovers older than a day (an upload that was cut off, an unfinished restore). */
    public static function cleanTmp(): void
    {
        $dir = storage_dir('backups/tmp');
        if (!is_dir($dir)) return;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            if ($f->getMTime() > time() - 86400) continue;
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
    }

    public static function rmTree(string $dir): void
    {
        if (!is_dir($dir)) return;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        @rmdir($dir);
    }
}
