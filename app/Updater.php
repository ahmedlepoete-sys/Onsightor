<?php
declare(strict_types=1);

/**
 * Installs update packages uploaded in Settings → Updates.
 *
 * Package = .zip with update.json at its root (or inside one top folder):
 *   {"app":"personal-analytics","version":"1.2.1","requires":"1.2.0","notes":"…",
 *    "files":{"app/Db.php":"<sha256>", …}, "delete":["app/Old.php"]}
 * Only files listed in "files" are installed, each must match its SHA-256.
 * Never touched: config/, database/, storage/, public/_boot.php, and install.php if you deleted it.
 * Before writing, changed files are backed up to storage/updates/<id>/ and the database is backed up,
 * so any update can be rolled back from Settings.
 */
final class Updater
{
    public const APP_ID = 'personal-analytics';
    private const PROTECTED = ['config/', 'database/', 'storage/'];
    private const PRESERVE = ['public/_boot.php'];
    private const MAX_FILES = 2000;
    private const MAX_FILE_BYTES = 8 * 1048576;

    public static function dir(): string
    {
        $d = APP_ROOT . '/storage/updates';
        if (!is_dir($d)) @mkdir($d, 0750, true);
        return $d;
    }

    public static function available(): ?string
    {
        if (!class_exists('ZipArchive')) return 'The PHP zip extension is not enabled (needed to read update packages).';
        foreach (['app', 'public', 'cron'] as $d) {
            if (!is_writable(APP_ROOT . '/' . $d)) return "The folder $d/ is not writable by PHP, so files cannot be replaced.";
        }
        return null;
    }

    public static function safePath(string $p): bool
    {
        if ($p === '' || strlen($p) > 200 || str_contains($p, '\\') || str_contains($p, '..') || str_contains($p, '//')) return false;
        if ($p[0] === '/' || preg_match('~^[a-z]:~i', $p)) return false;
        if (!preg_match('~^[A-Za-z0-9._/-]+$~', $p)) return false;
        foreach (explode('/', $p) as $seg) if ($seg === '' || ($seg[0] === '.' && $seg !== '.htaccess')) return false;
        foreach (self::PROTECTED as $pre) if (str_starts_with($p, $pre)) return false;
        return true;
    }

    /**
     * Read and fully verify a package. Throws RuntimeException with a readable message.
     * @return array{manifest:array, files:array<string,string>, plan:array}
     */
    /** Onsightor's release key: packages for Onsightor builds must carry an Ed25519 signature made with its private half. */
    public const RELEASE_KEY = 'IkO8JWtfEOAtVN8+qRtxUsKzeh/wOu/pvUo/oZWBvds=';   // the owner's key since 1.0.4 (signed at home)

    /** Onsightor builds (free or premium) accept only signed packages; a private copy with edition "full" doesn't need them. */
    public static function signatureRequired(): bool
    {
        return edition() !== 'full';
    }

    public static function inspect(string $zipFile, bool $requireSignature = false): array
    {
        if (!class_exists('ZipArchive')) throw new RuntimeException('PHP zip extension missing.');
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) throw new RuntimeException('This is not a valid .zip file.');
        $prefix = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = (string)$zip->getNameIndex($i);
            if ($n === 'update.json') { $prefix = ''; break; }
            if (preg_match('~^([^/]+/)update\.json$~', $n, $m)) { $prefix = $m[1]; break; }
        }
        if ($prefix === null) { $zip->close(); throw new RuntimeException('No update.json found: this is not an update package for this app.'); }
        $raw = (string)$zip->getFromName($prefix . 'update.json');
        if (self::signatureRequired() || $requireSignature) {
            if (!function_exists('sodium_crypto_sign_verify_detached')) { $zip->close(); throw new RuntimeException('Updates need the PHP sodium extension to check their signature. Ask your host to turn it on.'); }
            $sig = base64_decode(trim((string)$zip->getFromName($prefix . 'update.sig')), true);
            if (!$sig || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || !sodium_crypto_sign_verify_detached($sig, $raw, base64_decode(self::RELEASE_KEY))) {
                $zip->close();
                throw new RuntimeException('This package is not signed by Onsightor, or was changed after signing. Download updates only from onsightor.com.');
            }
        }
        $m = json_decode($raw, true);
        if (!is_array($m) || ($m['app'] ?? '') !== self::APP_ID) { $zip->close(); throw new RuntimeException('update.json is invalid or belongs to another application.'); }
        $ver = (string)($m['version'] ?? '');
        if (!preg_match('~^\d+\.\d+\.\d+$~', $ver)) { $zip->close(); throw new RuntimeException('Invalid version in update.json.'); }
        $req = (string)($m['requires'] ?? '0.0.0');
        if (version_compare(APP_VERSION, $req, '<')) { $zip->close(); throw new RuntimeException("This update needs version $req or newer first (you have " . APP_VERSION . ').'); }
        $list = $m['files'] ?? [];
        if (!is_array($list) || !$list || count($list) > self::MAX_FILES) { $zip->close(); throw new RuntimeException('update.json lists no files.'); }

        $files = []; $plan = ['changed' => [], 'added' => [], 'same' => [], 'skipped' => [], 'delete' => []];
        foreach ($list as $path => $sha) {
            $path = (string)$path;
            if (!self::safePath($path)) { $zip->close(); throw new RuntimeException("Refused unsafe path in package: $path"); }
            if (!is_string($sha) || !preg_match('~^[a-f0-9]{64}$~', $sha)) { $zip->close(); throw new RuntimeException("Missing checksum for $path"); }
            $stat = $zip->statName($prefix . $path);
            if (!$stat) { $zip->close(); throw new RuntimeException("File listed but missing from the zip: $path"); }
            if ($stat['size'] > self::MAX_FILE_BYTES) { $zip->close(); throw new RuntimeException("File too large: $path"); }
            $data = $zip->getFromName($prefix . $path);
            if ($data === false || !hash_equals($sha, hash('sha256', $data))) { $zip->close(); throw new RuntimeException("Checksum mismatch for $path — the package is damaged or was modified."); }
            $target = APP_ROOT . '/' . $path;
            if (in_array($path, self::PRESERVE, true) && is_file($target)) { $plan['skipped'][] = $path . ' (kept your copy)'; continue; }
            if ($path === 'public/install.php' && !is_file($target)) { $plan['skipped'][] = $path . ' (you deleted it — not restored)'; continue; }
            if (is_file($target) && hash_equals($sha, (string)hash_file('sha256', $target))) { $plan['same'][] = $path; continue; }
            $plan[is_file($target) ? 'changed' : 'added'][] = $path;
            $files[$path] = $data;
        }
        foreach ((array)($m['delete'] ?? []) as $path) {
            $path = (string)$path;
            if (self::safePath($path) && is_file(APP_ROOT . '/' . $path) && !isset($list[$path])) $plan['delete'][] = $path;
        }
        $zip->close();
        return ['manifest' => $m, 'files' => $files, 'plan' => $plan];
    }

    /** Install a verified package. Returns the backup id (used for rollback). */
    public static function apply(string $zipFile): string
    {
        if ($err = self::available()) throw new RuntimeException($err);
        $pkg = self::inspect($zipFile);
        $m = $pkg['manifest']; $files = $pkg['files']; $plan = $pkg['plan'];
        if (!$files && !$plan['delete']) throw new RuntimeException('Nothing to install: every file is already up to date.');

        // Pre-flight: every target must be writable before we touch anything.
        foreach (array_merge(array_keys($files), $plan['delete']) as $path) {
            $target = APP_ROOT . '/' . $path;
            $dir = dirname($target);
            while (!is_dir($dir)) $dir = dirname($dir);
            if ((is_file($target) && !is_writable($target)) || !is_writable($dir)) throw new RuntimeException("Cannot write $path (permissions). Nothing was changed.");
        }

        $id = gmdate('Ymd-His') . '-' . APP_VERSION . '-to-' . $m['version'];
        $bdir = self::dir() . '/' . $id;
        if (!@mkdir($bdir . '/files', 0750, true)) throw new RuntimeException('Cannot create a backup folder in storage/updates. Nothing was changed.');
        foreach (array_merge($plan['changed'], $plan['delete']) as $path) {
            $dst = $bdir . '/files/' . $path;
            @mkdir(dirname($dst), 0750, true);
            if (!copy(APP_ROOT . '/' . $path, $dst)) throw new RuntimeException("Backup of $path failed. Nothing was changed.");
        }
        // The database is copied before any file changes; no backup, no update.
        $dbBackup = Maintenance::backup();
        if (str_starts_with($dbBackup, 'backup failed')) {
            @rmdir($bdir . '/files'); @rmdir($bdir);
            throw new RuntimeException('The database backup failed, so nothing was installed (' . substr($dbBackup, 15) . '). Check free disk space and that storage/backups can be written to.');
        }
        $meta = ['id' => $id, 'from' => APP_VERSION, 'to' => $m['version'], 'at' => time(), 'notes' => (string)($m['notes'] ?? ''),
            'changed' => $plan['changed'], 'added' => $plan['added'], 'deleted' => $plan['delete'], 'db_backup' => $dbBackup];
        file_put_contents($bdir . '/backup.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $written = [];
        try {
            foreach ($files as $path => $data) {
                self::writeFile(APP_ROOT . '/' . $path, $data);
                $written[] = $path;
            }
            foreach ($plan['delete'] as $path) @unlink(APP_ROOT . '/' . $path);
        } catch (Throwable $e) {
            self::restore($meta, $bdir);   // put everything back
            throw new RuntimeException('Update failed and was undone: ' . $e->getMessage());
        }
        self::clearOpcache(array_merge($written, $plan['delete']));
        self::log(['action' => 'update', 'from' => APP_VERSION, 'to' => $m['version'], 'at' => time(), 'id' => $id,
            'files' => count($written), 'deleted' => count($plan['delete'])]);
        app_log('Updated ' . APP_VERSION . ' → ' . $m['version'] . ' (' . count($written) . ' files)');
        return $id;
    }

    private static function writeFile(string $target, string $data): void
    {
        $dir = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new RuntimeException('Cannot create folder ' . $dir);
        $tmp = $target . '.upd-' . bin2hex(random_bytes(3));
        if (file_put_contents($tmp, $data, LOCK_EX) === false) throw new RuntimeException('Cannot write ' . $target);
        if (is_file($target)) @chmod($tmp, fileperms($target) & 0777); else @chmod($tmp, 0644);
        if (!@rename($tmp, $target)) { @unlink($tmp); throw new RuntimeException('Cannot replace ' . $target); }
    }

    private static function restore(array $meta, string $bdir): void
    {
        foreach (array_merge($meta['changed'], $meta['deleted']) as $path) {
            $src = $bdir . '/files/' . $path;
            if (is_file($src)) self::writeFile(APP_ROOT . '/' . $path, (string)file_get_contents($src));
        }
        foreach ($meta['added'] as $path) @unlink(APP_ROOT . '/' . $path);
        self::clearOpcache(array_merge($meta['changed'], $meta['deleted'], $meta['added']));
    }

    /** Undo an update: restore the backed-up files and remove files it added. */
    public static function rollback(string $id): array
    {
        if (!preg_match('~^[0-9A-Za-z.\-]+$~', $id)) throw new RuntimeException('Invalid backup id.');
        $bdir = self::dir() . '/' . $id;
        $meta = json_decode((string)@file_get_contents($bdir . '/backup.json'), true);
        if (!is_array($meta)) throw new RuntimeException('Backup not found.');
        if (!empty($meta['rolled_back'])) throw new RuntimeException('This update was already rolled back.');
        self::restore($meta, $bdir);
        $meta['rolled_back'] = time();
        file_put_contents($bdir . '/backup.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        self::log(['action' => 'rollback', 'from' => $meta['to'], 'to' => $meta['from'], 'at' => time(), 'id' => $id]);
        app_log('Rolled back ' . $meta['to'] . ' → ' . $meta['from']);
        return $meta;
    }

    /** Backups that can be rolled back, newest first. */
    public static function backups(): array
    {
        $out = [];
        foreach (glob(self::dir() . '/*/backup.json') ?: [] as $f) {
            $m = json_decode((string)file_get_contents($f), true);
            if (is_array($m)) $out[] = $m;
        }
        usort($out, fn($a, $b) => $b['at'] <=> $a['at']);
        return $out;
    }

    /** Keep the newest N update backups. */
    public static function prune(int $keep = 5): void
    {
        foreach (array_slice(self::backups(), $keep) as $m) self::rrmdir(self::dir() . '/' . $m['id']);
    }

    private static function rrmdir(string $d): void
    {
        if (!is_dir($d) || !str_starts_with(realpath($d) ?: '', realpath(self::dir()) ?: "\0")) return;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        @rmdir($d);
    }

    private static function clearOpcache(array $paths): void
    {
        if (!function_exists('opcache_invalidate')) return;
        foreach ($paths as $p) @opcache_invalidate(APP_ROOT . '/' . $p, true);
        if (function_exists('opcache_reset')) @opcache_reset();
    }

    private static function log(array $entry): void
    {
        $h = json_decode((string)Db::setting('update_history', '[]'), true) ?: [];
        array_unshift($h, $entry);
        Db::setSetting('update_history', json_encode(array_slice($h, 0, 30)));
    }

    public static function history(): array
    {
        $st = Db::get()->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
        $st->execute(['update_history']);
        return json_decode((string)$st->fetchColumn(), true) ?: [];
    }

    /** Build a package (used by deploy/make-update.php). $since = older copy of the app to diff against. */
    public static function build(string $srcRoot, string $version, string $outZip, ?string $since = null, string $notes = '', string $requires = '1.2.0'): array
    {
        $srcRoot = rtrim($srcRoot, '/');
        $files = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcRoot, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $rel = substr($f->getPathname(), strlen($srcRoot) + 1);
            $rel = str_replace('\\', '/', $rel);
            if (!self::safePath($rel) || str_ends_with($rel, '.gitkeep') || str_starts_with($rel, 'tests/fixtures/') || str_starts_with($rel, 'deploy/geo/')) continue;
            if ($since !== null && is_file($since . '/' . $rel) && hash_file('sha256', $since . '/' . $rel) === hash_file('sha256', $f->getPathname())) continue;
            $files[$rel] = hash_file('sha256', $f->getPathname());
        }
        ksort($files);
        $delete = [];
        if ($since !== null) {
            $it2 = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($since, FilesystemIterator::SKIP_DOTS));
            foreach ($it2 as $f) {
                $rel = str_replace('\\', '/', substr($f->getPathname(), strlen(rtrim($since, '/')) + 1));
                if ($f->isFile() && self::safePath($rel) && !is_file($srcRoot . '/' . $rel)) $delete[] = $rel;
            }
        }
        $manifest = ['app' => self::APP_ID, 'version' => $version, 'requires' => $requires, 'released' => gmdate('Y-m-d'),
            'notes' => $notes, 'files' => $files, 'delete' => $delete];
        $zip = new ZipArchive();
        if ($zip->open($outZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot create zip');
        $zip->addFromString('update.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        foreach ($files as $rel => $_) $zip->addFile($srcRoot . '/' . $rel, $rel);
        $zip->close();
        return $manifest;
    }
}
