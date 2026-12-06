<?php
declare(strict_types=1);

/**
 * Country/city lookup. Order:
 *  1. Cloudflare CF-IPCountry header (only when trusted_proxy = cloudflare)
 *  2. First .mmdb file found in database/geo/ (GeoLite2-City, DB-IP City Lite, ...)
 * The IP is used only for this lookup and is never stored.
 */
final class Geo
{
    private static ?Mmdb $db = null;
    private static bool $tried = false;

    public static function file(): ?string
    {
        $files = glob(APP_ROOT . '/database/geo/*.mmdb') ?: [];
        // Prefer city databases, then the most recently updated file
        usort($files, fn($a, $b) => [(int)!stripos(basename($a), 'city'), -filemtime($a)] <=> [(int)!stripos(basename($b), 'city'), -filemtime($b)]);
        return $files[0] ?? null;
    }

    /** DB-IP data is free under CC BY 4.0, which asks for a link wherever its results are shown. */
    public static function credit(): string
    {
        $f = self::file();
        return $f && stripos(basename($f), 'dbip') === 0
            ? '<p class="geo-credit">Countries: <a href="https://db-ip.com" target="_blank" rel="noopener">IP Geolocation by DB-IP</a></p>' : '';
    }

    /** @return array{0:?string,1:?string} [country_code, city] */
    public static function lookup(string $ip, ?string $cfCountry = null): array
    {
        // '--' = the address is known to be a proxy's (e.g. Cloudflare's), not the visitor's: don't guess from it.
        if ($cfCountry === '--') return [null, null];
        $country = null;
        if ($cfCountry !== null && preg_match('/^[A-Z]{2}$/', $cfCountry) && !in_array($cfCountry, ['XX', 'T1'], true)) {
            $country = $cfCountry;
        }
        if (!self::$tried) {
            self::$tried = true;
            $f = self::file();
            if ($f) {
                try { self::$db = new Mmdb($f); } catch (Throwable $e) { app_log('GeoIP: ' . $e->getMessage()); }
            }
        }
        $city = null;
        if (self::$db) {
            try {
                $r = self::$db->lookup($ip);
                if ($r) {
                    // MaxMind/DB-IP layout (country.iso_code), or the compact layout of the bundled file (country_code).
                    $country ??= $r['country']['iso_code'] ?? ($r['registered_country']['iso_code'] ?? ($r['country_code'] ?? null));
                    $city = $r['city']['names']['en'] ?? null;
                }
            } catch (Throwable $e) {
                app_log('GeoIP lookup: ' . $e->getMessage());
            }
        }
        return [$country ? strtoupper((string)$country) : null, $city ? mb_substr((string)$city, 0, 80) : null];
    }
}
