<?php
declare(strict_types=1);

/**
 * Daily housekeeping: data retention, salt removal, rate-limit cleanup, backups, optimisation.
 * Runs from cron (cron/cron.php) or, when cron is not set up, lazily once a day on dashboard load.
 */
final class Maintenance
{
    public static function dueLazy(): bool
    {
        return (int)Db::setting('last_maintenance', '0') < time() - 86400;
    }

    public static function run(bool $withBackup = true): array
    {
        $db = Db::get();
        $log = [];
        $days = max(30, (int)Db::setting('retention_days', '730'));
        $cut = time() - $days * 86400;

        $db->exec('BEGIN IMMEDIATE');
        $st = $db->prepare('DELETE FROM events WHERE ts < ?');       $st->execute([$cut]); $log[] = 'events removed: ' . $st->rowCount();
        $st = $db->prepare('DELETE FROM sessions WHERE started_at < ?'); $st->execute([$cut]); $log[] = 'sessions removed: ' . $st->rowCount();
        // Salts older than yesterday are destroyed: old visitor hashes can then never be linked again.
        $db->prepare('DELETE FROM salts WHERE day < ?')->execute([gmdate('Y-m-d', time() - 86400)]);
        $db->prepare('DELETE FROM rate_limits WHERE win < ?')->execute([intdiv(time(), 60) - 60]);
        $db->exec('DELETE FROM rate_limits WHERE k LIKE \'login:%\' AND win < ' . (intdiv(time(), 900) - 4));
        $db->exec('DELETE FROM rate_limits WHERE k LIKE \'lockout:%\' AND win < ' . (time() - 2 * 86400));
        $db->exec('COMMIT');

        $log[] = 'recordings removed: ' . Recordings::purge();
        $log[] = 'old sign-in sessions removed: ' . Auth::purgeSessions();
        if ($withBackup) $log[] = self::backup();
        $db->exec('PRAGMA optimize');
        $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        Db::setSetting('last_maintenance', (string)time());
        try { $log[] = Ping::run(); } catch (Throwable $e) { $log[] = 'install report failed: ' . $e->getMessage(); }
        try { $log[] = UpdateCheck::run(); } catch (Throwable $e) { $log[] = 'update check failed: ' . $e->getMessage(); }
        try { $log[] = Announcements::run(); } catch (Throwable $e) { $log[] = 'announcements failed: ' . $e->getMessage(); }
        return $log;
    }

    /** Consistent online backup using VACUUM INTO (SQLite ≥ 3.27). Keeps the newest N copies. */
    public static function backup(): string
    {
        $dir = APP_ROOT . '/storage/backups';
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        $file = $dir . '/analytics-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.sqlite';
        try {
            Db::get()->prepare('VACUUM INTO ?')->execute([$file]);
        } catch (Throwable $e) {
            app_log('Backup failed: ' . $e->getMessage());
            return 'backup failed: ' . $e->getMessage();
        }
        $keep = max(1, (int)Db::setting('backups_keep', '7'));
        $files = glob($dir . '/analytics-*.sqlite') ?: [];
        rsort($files);
        foreach (array_slice($files, $keep) as $old) @unlink($old);
        return 'backup: ' . basename($file);
    }
}
