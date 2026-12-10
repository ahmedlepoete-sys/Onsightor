<?php
declare(strict_types=1);

/**
 * Install report to onsightor.com, twice a day (shown in the installer, Settings and the README).
 * Sends: a random ID made for this purpose, the version, the edition, the dashboard's domain,
 * how many websites it tracks, which premium features are switched on, and the licence key if any.
 * Never visitor data, IP addresses or the tracked websites' names.
 */
final class Ping
{
    public static function enabled(): bool
    {
        // Onsightor builds only (free or premium); a private copy with edition "full" never reports.
        return !is_demo() && edition() !== 'full' && config('ping_url', 'https://onsightor.com/ping') !== '';
    }

    public static function installId(): string
    {
        $id = (string)Db::setting('install_id', '');
        if (!preg_match('~^[a-f0-9]{32}$~', $id)) {
            $id = bin2hex(random_bytes(16));
            Db::setSetting('install_id', $id);
        }
        return $id;
    }

    /** What is sent, also shown in Settings so the owner can see it. */
    public static function payload(): array
    {
        $sites = Db::get()->query('SELECT * FROM websites')->fetchAll();
        $features = [];
        foreach ($sites as $s) { if (Recordings::enabled($s)) { $features[] = 'recordings'; break; } }
        if (Gsc::configured()) $features[] = 'gsc';
        return [
            'id' => self::installId(),
            'v' => APP_VERSION,
            'e' => has_premium() ? 'premium' : 'free',
            'd' => strtolower((string)parse_url((string)config('app_url', ''), PHP_URL_HOST)),
            'n' => count($sites),
            'f' => $features,
            'k' => (string)config('licence_key', ''),
        ];
    }

    /** Twice a day; a little early, so the hourly cron job never skips a turn. */
    private const EVERY = 12 * 3600 - 1800;

    public static function due(): bool
    {
        return self::enabled() && (int)Db::setting('ping_last', '0') <= time() - self::EVERY;
    }

    /** Send after the page is sent (PHP-FPM), when cron is not set up. */
    public static function lazy(): void
    {
        if (!function_exists('fastcgi_finish_request') || !self::due()) return;
        Db::setSetting('ping_last', (string)time());   // no second report from a parallel page load
        register_shutdown_function(function () {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            try { self::run(true); } catch (Throwable $e) { app_log('install report: ' . $e->getMessage()); }
        });
    }

    /** Called by cron every hour, the daily maintenance and lazily from the dashboard; sends twice a day. */
    public static function run(bool $force = false): string
    {
        if (!self::enabled()) return 'install report: off';
        if (!$force && !self::due()) return 'install report: sent recently';
        $url = (string)config('ping_url', 'https://onsightor.com/ping');
        $body = json_encode(self::payload(), JSON_UNESCAPED_SLASHES);
        $code = 0;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP]);
            curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
        } else {
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $body,
                'timeout' => 5, 'ignore_errors' => true, 'follow_location' => 0]]);
            @file_get_contents($url, false, $ctx);
            if (isset($http_response_header[0]) && preg_match('~\s(\d{3})\s~', $http_response_header[0], $m)) $code = (int)$m[1];
        }
        // Mark as done even on failure, so a slow or offline onsightor.com never slows this install down.
        Db::setSetting('ping_last', (string)time());
        return 'install report: ' . ($code >= 200 && $code < 300 ? 'sent' : 'not reached (' . $code . ')');
    }
}
