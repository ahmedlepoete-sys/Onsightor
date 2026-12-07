<?php
declare(strict_types=1);

/**
 * Monthly automatic download of the free DB-IP Lite database (CC BY 4.0, no account needed).
 * Setting geoip_auto: off | country (~8 MB) | city (~130 MB on disk, adds city names).
 * Runs from cron (checks daily, downloads when a new month is published) or "Update now" in Settings.
 */
final class GeoUpdate
{
    /** @var callable|null fn(string $url, string $destFile): int  HTTP status — injectable for tests */
    public static $downloader = null;

    /**
     * Until the owner chooses, installs download countries + cities every month. A copy that already uses its own
     * .mmdb file (anything but the country file shipped in the zip) is left alone.
     */
    public static function mode(): string
    {
        $m = (string)Db::setting('geoip_auto', '');
        if ($m === '') return self::ownFile() ? 'off' : 'city';
        return in_array($m, ['country', 'city'], true) ? $m : 'off';
    }

    private static function ownFile(): bool
    {
        foreach (glob(APP_ROOT . '/database/geo/*.mmdb') ?: [] as $f) {
            if (!in_array(basename($f), ['dbip-country-lite.mmdb', 'dbip-city-lite.mmdb'], true)) return true;
        }
        return false;
    }

    /**
     * Without cron, start a due download after the page has been sent (the city file is large), at most once a day.
     */
    public static function lazy(): void
    {
        // Only where PHP can finish the page first (PHP-FPM); elsewhere cron or "Save and update now" does it.
        if (is_demo() || !function_exists('fastcgi_finish_request') || !self::due()) return;
        Db::setSetting('geoip_checked_at', (string)time());   // no second attempt from a parallel page load
        register_shutdown_function(function () {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            ignore_user_abort(true);
            try { self::run(); } catch (Throwable $e) { app_log('GeoIP update: ' . $e->getMessage()); }
        });
    }

    public static function target(string $mode): string
    {
        return APP_ROOT . '/database/geo/dbip-' . $mode . '-lite.mmdb';
    }

    public static function url(string $mode, string $month): string
    {
        return 'https://download.db-ip.com/free/dbip-' . $mode . '-lite-' . $month . '.mmdb.gz';
    }

    /** True when the auto-managed file is missing or from an earlier month. */
    public static function due(?int $now = null): bool
    {
        $mode = self::mode();
        if ($mode === 'off') return false;
        $now ??= time();
        if ((int)Db::setting('geoip_checked_at', '0') > $now - 86400) return false;   // check once a day
        return (string)Db::setting('geoip_month', '') !== gmdate('Y-m', $now) || !is_file(self::target($mode));
    }

    private static function download(string $url, string $dest): int
    {
        if (self::$downloader) return (self::$downloader)($url, $dest);
        if (!function_exists('curl_init')) throw new RuntimeException('The PHP curl extension is needed to download GeoIP updates.');
        $fh = fopen($dest, 'wb');
        if (!$fh) throw new RuntimeException('Cannot write to database/geo/.');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 600, CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_USERAGENT => 'PersonalAnalytics/' . APP_VERSION]);
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fh);
        if ($ok === false) throw new RuntimeException('Download failed: ' . $err);
        return $code;
    }

    /** Download, unpack, validate and install. Returns a human-readable result. Throws on failure. */
    public static function run(bool $force = false, ?int $now = null): string
    {
        $mode = self::mode();
        if ($mode === 'off') return 'Automatic GeoIP updates are off.';
        $now ??= time();
        Db::setSetting('geoip_checked_at', (string)$now);
        @set_time_limit(900);
        $dir = APP_ROOT . '/database/geo';
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) throw new RuntimeException('Cannot create database/geo/.');
        $gz = $dir . '/.download-' . bin2hex(random_bytes(4)) . '.gz';
        $tmp = $dir . '/.unpack-' . bin2hex(random_bytes(4)) . '.mmdb';
        try {
            // The new month is published during the first days; fall back to last month's file.
            $month = null;
            foreach ([gmdate('Y-m', $now), gmdate('Y-m', strtotime('first day of last month', $now))] as $m) {
                if (!$force && $m === Db::setting('geoip_month') && is_file(self::target($mode))) return 'GeoIP database is already up to date (' . $m . ').';
                $code = self::download(self::url($mode, $m), $gz);
                if ($code === 200 && filesize($gz) > 1000) { $month = $m; break; }
            }
            if ($month === null) throw new RuntimeException('DB-IP did not provide a file (tried this month and last month).');
            $in = gzopen($gz, 'rb'); $out = fopen($tmp, 'wb');
            if (!$in || !$out) throw new RuntimeException('Cannot unpack the download.');
            while (!gzeof($in)) { $buf = gzread($in, 1 << 20); if ($buf === false) break; fwrite($out, $buf); }
            gzclose($in); fclose($out);
            // Validate before replacing the working file
            $db = new Mmdb($tmp);
            $type = $db->databaseType();
            if (!preg_match('~country|city~i', $type)) throw new RuntimeException('Downloaded file is not a GeoIP database (' . $type . ').');
            unset($db);
            if (!@rename($tmp, self::target($mode))) throw new RuntimeException('Cannot install the new file in database/geo/.');
            // Remove the other auto-managed file (switching country ↔ city)
            $other = self::target($mode === 'city' ? 'country' : 'city');
            if (is_file($other)) @unlink($other);
            Db::setSetting('geoip_month', $month);
            Db::setSetting('geoip_error', '');
            app_log("GeoIP updated: DB-IP $mode lite $month");
            return "GeoIP updated: DB-IP $mode lite $month.";
        } catch (Throwable $e) {
            Db::setSetting('geoip_error', mb_substr($e->getMessage(), 0, 300));
            throw $e;
        } finally {
            @unlink($gz); @unlink($tmp);
        }
    }
}
