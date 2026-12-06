<?php
declare(strict_types=1);

/**
 * Downloads each website's own favicon (from the homepage's <link rel="icon">, else /favicon.ico),
 * checks it really is an image, and stores it privately in storage/favicons/.
 * Served to the signed-in dashboard only (index.php?p=favicon). Refreshed weekly by cron.
 */
final class Favicons
{
    private const MAX_PAGE = 400_000;
    private const MAX_ICON = 200_000;
    /** @var callable|null fn(string $url, int $max): array{0:int,1:string,2:string} [status, body, final url] — tests */
    public static $transport = null;

    public static function dir(): string
    {
        $d = APP_ROOT . '/storage/favicons';
        if (!is_dir($d)) @mkdir($d, 0750, true);
        return $d;
    }

    /** @var callable|null fn(string $host): string[] IPs — injectable for tests */
    public static $resolver = null;

    /** Hostname that is safe for the server to contact: a public DNS name resolving only to public IPs. */
    public static function publicIp(string $host): ?string
    {
        $host = strtolower(rtrim($host, '.'));
        if (!preg_match('~^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$~', $host)) return null;   // names only, no IP literals
        if (preg_match('~(^|\.)(localhost|local|internal|intranet|lan|home|corp|localdomain|test|invalid|example|onion)$~', $host)) return null;
        $ips = self::$resolver ? (self::$resolver)($host) : (gethostbynamel($host) ?: []);
        if (!self::$resolver && function_exists('dns_get_record')) {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
        }
        if (!$ips) return null;
        foreach ($ips as $ip) {   // every address must be public, or a DNS trick could point us inside
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return null;
            if (preg_match('~^(100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|0\.|169\.254\.|fe80:|fc|fd)~i', $ip)) return null;   // CGNAT, link-local, ULA
        }
        return $ips[0];
    }

    /**
     * GET with SSRF protection: only http(s) to public hosts, connection pinned to the checked IP,
     * redirects followed manually (each hop re-checked), size-capped. @return array{0:int,1:string,2:string}
     */
    private static function get(string $url, int $max): array
    {
        if (self::$transport) return (self::$transport)($url, $max);
        if (!function_exists('curl_init')) throw new RuntimeException('curl extension missing');
        for ($hop = 0; $hop < 4; $hop++) {
            $p = parse_url($url);
            if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host']) || isset($p['user'])) throw new RuntimeException('Refused URL');
            $port = (int)($p['port'] ?? (strtolower($p['scheme']) === 'https' ? 443 : 80));
            if (!in_array($port, [80, 443], true)) throw new RuntimeException('Refused port');
            $ip = self::publicIp($p['host']);
            if ($ip === null) throw new RuntimeException('Refused host ' . $p['host']);
            $buf = ''; $location = null;
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_RESOLVE => [$p['host'] . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; PersonalAnalytics/' . APP_VERSION . '; favicon)',
                CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$location) { if (stripos($h, 'location:') === 0) $location = trim(substr($h, 9)); return strlen($h); },
                CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buf, $max) { $buf .= $chunk; return strlen($buf) > $max ? 0 : strlen($chunk); }]);
            curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($code === 0) { $err = curl_error($ch); curl_close($ch); throw new RuntimeException('Cannot connect to ' . $p['host'] . ($err ? ' (' . $err . ')' : '')); }
            curl_close($ch);
            if ($code >= 300 && $code < 400 && $location) { $url = self::absolute($location, $url) ?? ''; continue; }
            return [$code, $buf, $url];
        }
        throw new RuntimeException('Too many redirects');
    }

    public static string $lastError = '';

    /** Real icon from Google's favicon service (fetched by our server; only the domain name is sent). */
    public static function googleIcon(string $domain): ?array
    {
        try {
            [$code, $img] = self::get('https://www.google.com/s2/favicons?sz=64&domain=' . rawurlencode($domain), self::MAX_ICON);
        } catch (Throwable $e) { self::$lastError = 'Google icon service: ' . $e->getMessage(); return null; }
        if ($code !== 200) { self::$lastError = 'Google has no icon for ' . $domain . ' (HTTP ' . $code . ')'; return null; }   // 404 = Google's generic globe
        $ext = self::sniff($img);
        return $ext ? [$img, $ext] : null;
    }

    /** Download one image URL (SSRF-safe, size-capped, type-sniffed). */
    public static function directIcon(string $url): ?array
    {
        try { [$code, $img] = self::get($url, self::MAX_ICON); } catch (Throwable $e) { self::$lastError = $e->getMessage(); return null; }
        if ($code !== 200 || strlen($img) > self::MAX_ICON) { self::$lastError = 'HTTP ' . $code . ' for ' . $url; return null; }
        $ext = self::sniff($img);
        return $ext ? [$img, $ext] : null;
    }

    /** Best icon for a domain: Google's service first (fast, works for sites that block bots), then the site itself. */
    public static function bestIcon(string $domain): ?array
    {
        self::$lastError = '';
        return self::googleIcon($domain) ?? self::findIcon($domain);
    }

    /** Find a domain's favicon on the site itself. @return array{0:string,1:string}|null [bytes, ext] */
    public static function findIcon(string $domain): ?array
    {
        $base = str_contains($domain, '/') ? 'https://' . $domain : 'https://' . $domain . '/';   // "host/path" = that exact page
        $html = '';
        try { [$code, $body, $final] = self::get($base, self::MAX_PAGE); if ($code === 200) { $html = $body; $base = $final; } else { self::$lastError = $domain . ' answered HTTP ' . $code; } } catch (Throwable $e) { self::$lastError = $e->getMessage(); }
        if ($html === '' && !str_starts_with($domain, 'www.') && !str_contains($domain, '/')) {   // some sites only answer on www.
            try { [$code, $body, $final] = self::get('https://www.' . $domain . '/', self::MAX_PAGE); if ($code === 200) { $html = $body; $base = $final; } } catch (Throwable $e) {}
        }
        foreach (array_slice(self::candidates($html, $base), 0, 5) as $url) {
            try { [$code, $img] = self::get($url, self::MAX_ICON); } catch (Throwable $e) { continue; }
            if ($code !== 200 || $img === '' || strlen($img) > self::MAX_ICON) continue;
            if ($ext = self::sniff($img)) return [$img, $ext];
        }
        if (self::$lastError === '') self::$lastError = 'No icon found on ' . $domain;
        return null;
    }

    /** Image type from the file's first bytes (never trust extensions or headers). */
    public static function sniff(string $b): ?string
    {
        if (str_starts_with($b, "\x89PNG\r\n\x1a\n")) return 'png';
        if (str_starts_with($b, "\x00\x00\x01\x00")) return 'ico';
        if (str_starts_with($b, 'GIF8')) return 'gif';
        if (str_starts_with($b, "\xFF\xD8\xFF")) return 'jpg';
        if (substr($b, 0, 4) === 'RIFF' && substr($b, 8, 4) === 'WEBP') return 'webp';
        $head = ltrim(substr($b, 0, 500));
        if (preg_match('~^(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE svg[^>]*>\s*)?<svg[\s>]~is', $head)) return 'svg';
        return null;
    }

    public static function mime(string $ext): string
    {
        return ['png' => 'image/png', 'ico' => 'image/x-icon', 'gif' => 'image/gif', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml'][$ext] ?? 'application/octet-stream';
    }

    private static function absolute(string $href, string $base): ?string
    {
        $href = html_entity_decode(trim($href), ENT_QUOTES);
        if ($href === '' || str_starts_with($href, 'data:')) return null;
        if (preg_match('~^https?://~i', $href)) return $href;
        $p = parse_url($base);
        if (!$p || empty($p['host'])) return null;
        $origin = ($p['scheme'] ?? 'https') . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($href, '//')) return ($p['scheme'] ?? 'https') . ':' . $href;
        if (str_starts_with($href, '/')) return $origin . $href;
        $dir = preg_replace('~/[^/]*$~', '/', $p['path'] ?? '/');
        return $origin . $dir . $href;
    }

    /** Candidate icon URLs from a homepage, best first. */
    public static function candidates(string $html, string $base): array
    {
        $found = [];
        if (preg_match_all('~<link\b[^>]*>~i', $html, $m)) {
            foreach ($m[0] as $tag) {
                if (!preg_match('~\brel\s*=\s*["\']?([^"\'>]+)~i', $tag, $r) || !preg_match('~\bhref\s*=\s*["\']([^"\']+)["\']~i', $tag, $h)) continue;
                $rel = strtolower($r[1]);
                if (!preg_match('~(^|\s)(icon|shortcut icon|apple-touch-icon)(\s|$)~', $rel) && !str_contains($rel, 'icon')) continue;
                $url = self::absolute($h[1], $base);
                if (!$url) continue;
                $size = preg_match('~sizes\s*=\s*["\'](\d+)x~i', $tag, $sz) ? (int)$sz[1] : 0;
                $score = (str_contains($rel, 'apple') ? 1 : 3) * 1000 + (str_ends_with(strtolower(parse_url($url, PHP_URL_PATH) ?? ''), '.svg') ? 500 : 0) + min($size, 256);
                $found[$url] = max($found[$url] ?? 0, $score);
            }
        }
        arsort($found);
        $out = array_keys($found);
        $out[] = self::absolute('/favicon.ico', $base);
        return array_values(array_unique(array_filter($out)));
    }

    /** Fetch and store a website's icon. Returns true when an icon was saved. */
    public static function refresh(array $site): bool
    {
        self::$lastError = '';
        $found = self::findIcon((string)$site['domain']) ?? self::googleIcon((string)$site['domain']);
        if (!$found) app_log('favicon ' . $site['domain'] . ': ' . self::$lastError);
        self::setSetting('favicon_error_' . (int)$site['id'], $found ? '' : self::$lastError);
        if ($found) {
            [$img, $ext] = $found;
            foreach (glob(self::dir() . '/' . (int)$site['id'] . '.*') ?: [] as $old) @unlink($old);
            $file = (int)$site['id'] . '.' . $ext;
            file_put_contents(self::dir() . '/' . $file, $img, LOCK_EX);
            Db::get()->prepare('UPDATE websites SET favicon = ?, favicon_at = ? WHERE id = ?')->execute([$file, time(), $site['id']]);
            return true;
        }
        Db::get()->prepare('UPDATE websites SET favicon_at = ? WHERE id = ?')->execute([time(), $site['id']]);
        return false;
    }

    // ------------------------------------------------------------ referrer / source icons

    /** Domain to show an icon for: a referrer domain, or the domain behind a source name ("ChatGPT" → chatgpt.com). */
    public static function domainFor(?string $label): ?string
    {
        $label = trim((string)$label);
        if ($label === '' || $label === 'Direct / none' || $label === '(unknown)' || $label === '(none)') return null;
        static $byName = null;
        if ($byName === null) {
            $byName = [];
            foreach (['ai', 'search', 'social', 'email'] as $cat) {
                foreach (Sources::lists()[$cat] as $key => $name) {
                    $k = strtolower($name);
                    if (!isset($byName[$k])) $byName[$k] = str_contains($key, '.') ? $key : $key . '.com';
                }
            }
            $byName['x (twitter)'] = 'x.com';
            $byName['google app'] = 'google.com';
        }
        $l = strtolower($label);
        if (isset($byName[$l])) return $byName[$l];
        $l = preg_replace('~^www\.~', '', $l);
        return preg_match('~^([a-z0-9-]+\.)+[a-z]{2,}$~', $l) ? $l : null;   // utm_source like "newsletter" has no icon
    }

    public static function refDir(): string
    {
        $d = self::dir() . '/ref';
        if (!is_dir($d)) @mkdir($d, 0750, true);
        return $d;
    }

    /**
     * Cached icon for a referrer domain: fetched on first use (rate-limited), kept 30 days;
     * failures are remembered for 7 days so we don't keep knocking. @return array{0:string,1:string}|null [path, ext]
     */
    /** An icon already in the cache, without fetching anything (for read.php, which must answer fast). */
    public static function cachedRef(string $domain): ?array
    {
        $domain = strtolower($domain);
        $ckey = ($ov = self::override($domain)) ? $domain . '|' . $ov : $domain;
        $st = Db::get()->prepare('SELECT file FROM icon_cache WHERE domain = ?');
        $st->execute([$ckey]);
        $file = (string)$st->fetchColumn();
        return $file !== '' && is_file(self::refDir() . '/' . $file) ? [self::refDir() . '/' . $file, pathinfo($file, PATHINFO_EXTENSION)] : null;
    }

    public static function refIcon(string $domain, ?int $now = null, bool $siteFirst = false): ?array
    {
        $now ??= time();
        $domain = strtolower($domain);
        $ckey = ($ov = self::override($domain)) ? $domain . '|' . $ov : $domain;   // new official icon → fresh fetch
        $db = Db::get();
        $st = $db->prepare('SELECT * FROM icon_cache WHERE domain = ?');
        $st->execute([$ckey]);
        $row = $st->fetch();
        $fresh = $row && ($row['file'] ? $now - (int)$row['fetched_at'] < 30 * 86400 : $now - (int)$row['fetched_at'] < 7 * 86400);
        // The demo's web pages only read icons the seeder already fetched (no outbound requests, no writes).
        $demoWeb = is_demo() && PHP_SAPI !== 'cli';
        if (!$fresh && !$demoWeb && Db::rateLimit('icon-fetch', 60, 3600)) {   // max 60 new fetches per hour
            self::$lastError = '';
            if (str_starts_with($domain, 'https://')) {   // a direct, official image URL
                $found = self::directIcon($domain);
            } elseif ($ov = self::override($domain)) {   // official icon for this referrer, normal lookup as fallback
                $found = self::findIcon($ov) ?? self::googleIcon($domain);
            } else {
                $host = strtok($domain, '/');
                $found = self::publicIp($host) === null ? null
                    : ($siteFirst ? (self::findIcon($domain) ?? self::googleIcon($host)) : (self::googleIcon($host) ?? self::findIcon($domain)));
            }
            $file = null;
            if ($found) {
                $file = sha1($ckey) . '.' . $found[1];
                foreach (glob(self::refDir() . '/' . sha1($ckey) . '.*') ?: [] as $old) @unlink($old);
                file_put_contents(self::refDir() . '/' . $file, $found[0], LOCK_EX);
            } elseif ($row && $row['file']) {
                $file = $row['file'];   // keep the old icon if a refresh fails
            }
            $db->prepare('INSERT INTO icon_cache(domain, file, fetched_at) VALUES(?, ?, ?) ON CONFLICT(domain) DO UPDATE SET file = excluded.file, fetched_at = excluded.fetched_at')
                ->execute([$ckey, $file, $now]);
            $row = ['file' => $file];
        }
        if ($row && !empty($row['file']) && is_file(self::refDir() . '/' . $row['file'])) {
            return [self::refDir() . '/' . $row['file'], pathinfo($row['file'], PATHINFO_EXTENSION)];
        }
        return null;
    }

    /**
     * Browsers & operating systems → the official page whose favicon is the product's icon.
     * Icons are fetched from these pages by our server (never drawn by us), then cached.
     */
    public const PRODUCTS = [
        // browsers
        'Chrome' => 'www.google.com/chrome', 'Firefox' => 'www.mozilla.org/firefox', 'Safari' => 'https://developer.apple.com/assets/elements/icons/safari/safari-128x128_2x.png',
        'Edge' => 'www.microsoft.com/edge', 'Opera' => 'www.opera.com/mini', 'Samsung Internet' => 'browser.samsung.com',
        'Yandex Browser' => 'browser.yandex.com', 'UC Browser' => 'www.ucweb.com', 'Vivaldi' => 'vivaldi.com',
        'Brave' => 'brave.com', 'In-app (Meta)' => 'www.facebook.com', 'Google app' => 'www.google.com',
        'TikTok' => 'www.tiktok.com', 'Snapchat' => 'www.snapchat.com', 'LinkedIn' => 'www.linkedin.com', 'Pinterest' => 'www.pinterest.com',
        'X' => 'x.com', 'LINE' => 'line.me',
        // operating systems
        'iOS' => 'www.apple.com', 'iPadOS' => 'www.apple.com', 'macOS' => 'www.apple.com', 'Android' => 'www.android.com',
        'Windows' => 'www.microsoft.com/windows', 'ChromeOS' => 'www.google.com/chromebook', 'Linux' => 'www.kernel.org',
    ];

    /** Referrers/sources whose icon should be the favicon of a specific page (host/path) instead of the homepage's. */
    public const REF_OVERRIDES = [
        'bing.com' => 'www.bing.com/msasignin/cobranding/logo',
    ];

    public static function override(string $domain): ?string
    {
        foreach (self::REF_OVERRIDES as $d => $url) if ($domain === $d || str_ends_with($domain, '.' . $d)) return $url;
        return null;
    }

    public static function productKey(?string $label): ?string
    {
        return self::PRODUCTS[(string)$label] ?? null;
    }

    /** Cron: warm the cache for referrers/sources seen in the last 30 days. Returns domains fetched. */
    public static function prefetchRefs(int $seconds = 60, ?int $now = null): int
    {
        $now ??= time();
        $stop = microtime(true) + $seconds;
        $since = $now - 30 * 86400;
        $st = Db::get()->prepare('SELECT label FROM (
                SELECT referrer_domain AS label, COUNT(*) n FROM sessions WHERE started_at >= ? AND referrer_domain IS NOT NULL GROUP BY 1
                UNION ALL SELECT source, COUNT(*) FROM sessions WHERE started_at >= ? AND source IS NOT NULL GROUP BY 1)
            GROUP BY label ORDER BY SUM(n) DESC LIMIT 300');
        $st->execute([$since, $since]);
        $cached = array_flip(Db::get()->query('SELECT domain FROM icon_cache')->fetchAll(PDO::FETCH_COLUMN));
        $done = 0;
        foreach (array_unique(self::PRODUCTS) as $k) {   // browser / OS icons
            if (isset($cached[$k]) || microtime(true) > $stop) continue;
            self::refIcon($k, $now, true);
            $done++;
        }
        foreach (array_unique(array_filter(array_map([self::class, 'domainFor'], $st->fetchAll(PDO::FETCH_COLUMN)))) as $d) {
            if (isset($cached[$d])) continue;
            if (microtime(true) > $stop) break;
            self::refIcon($d, $now);
            $done++;
        }
        return $done;
    }

    /** Neutral placeholder: coloured square with the initial (SVG). */
    public static function letterSvg(string $domain): string
    {
        $hue = hexdec(substr(md5($domain), 0, 2)) * 360 / 255;
        $letter = mb_strtoupper(mb_substr(preg_replace('~^www\.~', '', $domain), 0, 1)) ?: '?';
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><rect width="16" height="16" rx="3" fill="hsl(' . round($hue) . ',55%,42%)"/>'
            . '<text x="8" y="11.6" text-anchor="middle" font-family="Arial,sans-serif" font-size="10" font-weight="700" fill="#fff">' . htmlspecialchars($letter, ENT_XML1) . '</text></svg>';
    }

    /** Serve a referrer icon (or the letter placeholder) with inert-content headers. */
    public static function serveRef(string $domain, bool $siteFirst = false, ?string $letterFor = null): never
    {
        header_remove('Content-Security-Policy');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
        header('X-Content-Type-Options: nosniff');
        $icon = self::refIcon($domain, null, $siteFirst);
        if ($icon) {
            header('Content-Type: ' . self::mime($icon[1]));
            header('Cache-Control: private, max-age=604800');
            header('Content-Length: ' . filesize($icon[0]));
            readfile($icon[0]);
        } else {
            header('Content-Type: image/svg+xml');
            header('Cache-Control: private, max-age=86400');
            echo self::letterSvg($letterFor ?? $domain);
        }
        exit;
    }

    /**
     * Cron: sites without an icon are retried every 6 hours until one is found (new site, site not live yet,
     * temporary error); sites with an icon are refreshed weekly. $force = refresh every site now.
     */
    public static function refreshDue(bool $force = false, ?int $now = null): array
    {
        $now ??= time();
        $log = [];
        foreach (Sites::all() as $s) {
            $age = $now - (int)($s['favicon_at'] ?? 0);
            $due = $force || empty($s['favicon_at']) || (empty($s['favicon']) ? $age >= 6 * 3600 : $age >= 7 * 86400);
            if (!$due) continue;
            $log[] = 'favicon ' . $s['domain'] . ': ' . (self::refresh($s) ? 'updated' : 'not found yet');
        }
        return $log;
    }

    private static function setSetting(string $k, string $v): void { try { Db::setSetting($k, $v); } catch (Throwable $e) {} }

    /** Page-load safety net (works without cron): fetch one missing website icon, at most every 10 minutes. */
    public static function lazy(?int $now = null): void
    {
        $now ??= time();
        foreach (Sites::all() as $s) {
            if (!empty($s['favicon'])) continue;
            if ($now - (int)($s['favicon_at'] ?? 0) < 600) continue;
            self::refresh($s);
            return;
        }
    }

    public static function refreshAll(): array { return self::refreshDue(true); }

    /** Serve a stored icon with headers that make even SVG files inert. */
    public static function serve(array $site): never
    {
        $file = (string)($site['favicon'] ?? '');
        $path = self::dir() . '/' . basename($file);
        if ($file === '' || !preg_match('~^\d+\.(png|ico|gif|jpg|webp|svg)$~', $file) || !is_file($path)) { http_response_code(404); exit; }
        header_remove('Content-Security-Policy');
        header('Content-Type: ' . self::mime(pathinfo($file, PATHINFO_EXTENSION)));
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=86400');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }
}
