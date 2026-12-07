<?php
declare(strict_types=1);

/**
 * Receives hits from the browser tracker and the server-side API, filters them and writes
 * events + sessions. Every write for one hit happens in a single short IMMEDIATE transaction.
 */
final class Collector
{
    public const SESSION_TIMEOUT = 1800; // 30 minutes of inactivity ends a session
    private const MAX_PROPS = 20;

    private PDO $db;
    private int $now;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Db::get();
    }

    /** Browser hit. Returns a short status string (used by tests and logs). */
    public function handleBrowser(TrackRequest $r): string
    {
        $this->now = $r->now ?? time();
        if (strlen($r->body) > 16384) return 'too_large';
        $d = json_decode($r->body, true);
        if (!is_array($d)) return 'invalid';

        $site = Sites::bySiteId((string)($d['s'] ?? ''));
        if (!$site) return 'unknown_site';
        if (!empty($d['b'])) return 'bot';                     // navigator.webdriver
        if (UserAgent::isBot($r->userAgent)) return 'bot';
        if (MetaNet::owns($r->ip)) return 'bot';                 // Meta's servers checking a shared link, posing as Chrome
        if (self::ipExcluded($r->ip)) return 'excluded';

        // A tracking line copied from one of your sites to another still counts for the right site.
        $oh = null;
        if ($r->origin && $r->origin !== 'null') {
            $oh = strtolower((string)parse_url($r->origin, PHP_URL_HOST));
            $site = Sites::forHost($site, $oh);
            if (!$site) return 'origin_mismatch';
        }

        $type = (string)($d['t'] ?? '');
        if ($type === 'ping') return $this->ping($site, $d);
        if ($type !== 'pv' && $type !== 'ev') return 'invalid';

        $url = (string)($d['u'] ?? '');
        $parts = parse_url($url);
        if (!$parts || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) return 'invalid';
        $host = strtolower($parts['host']);
        if ($oh === null) {
            $site = Sites::forHost($site, $host);
            if (!$site) return 'host_mismatch';
        } elseif (!Sites::hostMatches($site, $host)) {
            return 'host_mismatch';
        }

        $eventId = self::cleanId($d['id'] ?? '');
        if ($eventId === null) return 'invalid';

        $name = 'pageview';
        $props = null;
        if ($type === 'ev') {
            $name = self::cleanName($d['n'] ?? '');
            if ($name === null) return 'invalid';
            $props = self::cleanProps($d['p'] ?? null);
            if ($props === false) return 'invalid';
        }

        $query = [];
        parse_str($parts['query'] ?? '', $query);
        $path = self::buildPath($parts['path'] ?? '/', $query, $site['keep_params']);

        $refDomain = '';
        $ref = (string)($d['r'] ?? '');
        $refKind = 'none';   // diagnostic: how the visit arrived (none = browser sent no referrer, self = from one of our own pages)
        if ($ref !== '') {
            $rh = Sources::refHost($ref);
            $refKind = $rh !== '' && Sites::hostMatches($site, $rh) ? 'self' : 'ext';
            if ($rh !== '' && !Sites::hostMatches($site, $rh)) $refDomain = mb_substr($rh, 0, 120);
        }
        // Link clicked inside an embed of this site on another site: the tracker tags it with that site.
        $from = strtolower((string)($query['pa_from'] ?? ''));
        if ($refKind !== 'ext' && preg_match('~^(?=.{1,120}$)[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$~', $from)
            && !Sites::hostMatches($site, $from)) {
            $refKind = 'ext';
            $refDomain = preg_replace('~^www\.~', '', $from);
        }
        $utm = [];
        foreach (['source', 'medium', 'campaign', 'term', 'content'] as $k) {
            $v = $query['utm_' . $k] ?? ($k === 'source' ? ($query['ref'] ?? null) : null);
            $utm[$k] = is_string($v) && $v !== '' ? mb_substr(trim($v), 0, 120) : null;
        }
        $paidClick = false;
        foreach (Sources::lists()['click_ids'] as $cid) if (isset($query[$cid])) { $paidClick = true; break; }
        $socialClick = null;
        foreach (Sources::lists()['social_click_ids'] as $cid => $net) if (isset($query[$cid])) { $socialClick = $net; break; }
        $hasClickId = $paidClick || $socialClick !== null;
        [$channel, $source] = Sources::classify($refDomain, $utm, $paidClick, $socialClick);
        if ($channel === 'direct' && $refKind === 'none' && ($app = UserAgent::inAppSource($r->userAgent))) {
            [$channel, $source] = $app;   // e.g. Google app on iPhone: no referrer, but the app says where it came from
        }

        $screenW = isset($d['w']) && is_numeric($d['w']) ? max(0, min(10000, (int)$d['w'])) : null;
        $ua = UserAgent::parse($r->userAgent, $screenW);
        [$country, $city] = Geo::lookup($r->ip, $r->cfCountry);
        $visitor = $this->visitorId($site, $r->ip, $r->userAgent, $d['v'] ?? null);
        $title = isset($d['ti']) && is_string($d['ti']) ? mb_substr(trim($d['ti']), 0, 200) : null;

        $this->db->exec('BEGIN IMMEDIATE');
        try {
            if (!Db::rateLimit('c:' . substr(hash('sha256', $r->ip . config('secret', '')), 0, 20), 240, 60)) {
                $this->db->exec('COMMIT');
                return 'rate_limited';
            }
            $session = $this->activeSession((int)$site['id'], $visitor);
            // Coming back from another site (Google, Bing, a campaign link…) starts a new visit with that source,
            // even within 30 minutes — otherwise it would be hidden inside the earlier visit's source.
            if ($session && $name === 'pageview') {
                $newArrival = ($refKind === 'ext' || $utm['source'] !== null || $utm['campaign'] !== null || $hasClickId)
                    && $channel !== 'direct'
                    && ([$channel, $source] !== [$session['channel'], $session['source']] || ($utm['campaign'] ?? null) !== ($session['utm_campaign'] ?? null));
                if ($newArrival) $session = null;
            }
            if (!$session) {
                $sessionId = bin2hex(random_bytes(10));
                $this->db->prepare('INSERT INTO sessions(website_id, session_id, visitor_id, started_at, last_activity, entry_path,
                        exit_path, channel, source, referrer_domain, utm_campaign, country, device, browser, os, city, screen_w, ref_kind)
                        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$site['id'], $sessionId, $visitor, $this->now, $this->now, $path, $path, $channel, $source,
                        $refDomain ?: null, $utm['campaign'], $country, $ua['device'], $ua['browser'], $ua['os'], $city, $screenW, $refKind]);
            } else {
                $sessionId = $session['session_id'];
                // Within a session the acquisition stays that of the session start (standard behaviour).
                $channel = $session['channel']; $source = $session['source'];
            }

            $ins = $this->db->prepare('INSERT OR IGNORE INTO events(website_id, event_id, visitor_id, session_id, name, ts, hostname,
                    path, title, referrer_domain, channel, source, utm_source, utm_medium, utm_campaign, utm_term, utm_content,
                    country, city, device, browser, os, screen_w, props)
                    VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $ins->execute([$site['id'], $eventId, $visitor, $sessionId, $name, $this->now, $host, $path, $title,
                $refDomain ?: null, $channel, $source, $utm['source'], $utm['medium'], $utm['campaign'], $utm['term'],
                $utm['content'], $country, $city, $ua['device'], $ua['browser'], $ua['os'], $screenW,
                $props ? json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null]);

            if ($ins->rowCount() === 0) {           // duplicate event_id
                $this->db->exec('COMMIT');
                return 'duplicate';
            }
            if ($name === 'pageview') {
                $this->db->prepare('UPDATE sessions SET pageviews = pageviews + 1, exit_path = ?, last_activity = ? WHERE session_id = ?')
                    ->execute([$path, $this->now, $sessionId]);
            } else {
                $this->db->prepare('UPDATE sessions SET events = events + 1, last_activity = ? WHERE session_id = ?')
                    ->execute([$this->now, $sessionId]);
            }
            $this->touchSite($site);
            $this->db->exec('COMMIT');
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        return 'ok';
    }

    /** Engagement update sent when a page is hidden/closed: visible seconds + max scroll depth. */
    private function ping(array $site, array $d): string
    {
        $pv = self::cleanId($d['pv'] ?? '');
        if ($pv === null) return 'invalid';
        $e  = isset($d['e']) && is_numeric($d['e']) ? (int)$d['e'] : 0;
        $sd = isset($d['sd']) && is_numeric($d['sd']) ? max(0, min(100, (int)$d['sd'])) : 0;

        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $st = $this->db->prepare("SELECT id, ts, engaged, scroll, session_id FROM events
                WHERE website_id = ? AND event_id = ? AND name = 'pageview'");
            $st->execute([$site['id'], $pv]);
            $row = $st->fetch();
            if (!$row || $this->now - (int)$row['ts'] > 6 * 3600) { $this->db->exec('COMMIT'); return 'stale'; }
            // Never more than the real time elapsed since the pageview (stops inflated values), max 4h.
            $e = max(0, min($e, $this->now - (int)$row['ts'] + 5, 14400));
            $delta = max(0, $e - (int)$row['engaged']);
            $scroll = max((int)$row['scroll'], $sd);
            $this->db->prepare('UPDATE events SET engaged = ?, scroll = ? WHERE id = ?')
                ->execute([max($e, (int)$row['engaged']), $scroll, $row['id']]);
            if ($delta > 0 && $row['session_id']) {
                $this->db->prepare('UPDATE sessions SET duration = duration + ?, last_activity = MAX(last_activity, ?) WHERE session_id = ?')
                    ->execute([$delta, $this->now, $row['session_id']]);
            }
            $this->db->exec('COMMIT');
        } catch (Throwable $ex) {
            $this->db->exec('ROLLBACK');
            throw $ex;
        }
        return 'ok';
    }

    /**
     * Server-side event. If the visitor's IP + user agent are forwarded, the event is attached to the
     * visitor's active browser session (so goals/conversions get a source). Otherwise it stands alone.
     */
    public function serverEvent(array $site, string $name, $props, ?string $url, ?string $ip, ?string $userAgent, ?string $eventId, ?int $now = null): string
    {
        $this->now = $now ?? time();
        $name = self::cleanName($name);
        if ($name === null) return 'invalid_event';
        $props = self::cleanProps($props);
        if ($props === false) return 'invalid_properties';
        $eventId = $eventId !== null ? self::cleanId($eventId) : bin2hex(random_bytes(12));
        if ($eventId === null) return 'invalid_event_id';

        $path = null; $host = null;
        if ($url) {
            $p = parse_url($url);
            if ($p && !empty($p['host'])) {
                $host = strtolower($p['host']);
                $q = []; parse_str($p['query'] ?? '', $q);
                $path = self::buildPath($p['path'] ?? '/', $q, $site['keep_params']);
            }
        }
        $visitor = 'server';
        $session = null;
        $country = $city = null; $ua = ['device' => null, 'browser' => null, 'os' => null];
        if ($ip && filter_var($ip, FILTER_VALIDATE_IP) && $userAgent) {
            $visitor = $this->visitorId($site, $ip, $userAgent);
            $session = $this->activeSession((int)$site['id'], $visitor);
            [$country, $city] = Geo::lookup($ip);
            $ua = UserAgent::parse($userAgent);
        }

        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $ins = $this->db->prepare('INSERT OR IGNORE INTO events(website_id, event_id, visitor_id, session_id, name, ts, hostname, path,
                    channel, source, country, city, device, browser, os, props) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $ins->execute([$site['id'], $eventId, $visitor, $session['session_id'] ?? null, $name, $this->now, $host, $path,
                $session['channel'] ?? null, $session['source'] ?? null, $session['country'] ?? $country, $city,
                $session['device'] ?? $ua['device'], $session['browser'] ?? $ua['browser'], $ua['os'],
                $props ? json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null]);
            if ($ins->rowCount() === 0) { $this->db->exec('COMMIT'); return 'duplicate'; }
            if ($session) {
                $this->db->prepare('UPDATE sessions SET events = events + 1 WHERE session_id = ?')->execute([$session['session_id']]);
            }
            $this->touchSite($site);
            $this->db->exec('COMMIT');
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        return $session ? 'ok_attached' : 'ok';
    }

    // ---------------------------------------------------------------- helpers

    private function activeSession(int $siteId, string $visitor): ?array
    {
        $st = $this->db->prepare('SELECT session_id, channel, source, utm_campaign, country, device, browser FROM sessions
            WHERE website_id = ? AND visitor_id = ? AND last_activity >= ? ORDER BY last_activity DESC LIMIT 1');
        $st->execute([$siteId, $visitor, $this->now - self::SESSION_TIMEOUT]);
        return $st->fetch() ?: null;
    }

    /** Daily-rotating salted hash. Cannot be reversed to an IP, and changes every UTC day. */
    private function visitorId(array $site, string $ip, string $ua, mixed $v = null): string
    {
        return self::visitorKey($site, $ip, $ua, $v, $this->now, $this->db);
    }

    /**
     * Anonymous visitor key. With the tracker's random browser ID (kept 13 months in the site's own storage) a
     * returning visitor is recognised across days; without it (old tracker, storage blocked, recognition off)
     * we fall back to a daily-rotating hash of IP + browser, recognised for one day only.
     */
    public static function visitorKey(array $site, string $ip, string $ua, mixed $v, int $now, ?PDO $db = null): string
    {
        if (is_string($v) && preg_match('~^[a-f0-9]{24}$~', $v) && Db::setting('visitor_recognition', '1') !== '0') {
            return substr(hash('sha256', 'vid|' . config('secret', '') . '|' . $site['site_id'] . '|' . $v), 0, 24);
        }
        $salt = self::salt(gmdate('Y-m-d', $now), $db ?? Db::get());
        return substr(hash('sha256', $salt . '|' . $site['site_id'] . '|' . $ip . '|' . $ua), 0, 24);
    }

    public static function salt(string $day, PDO $db): string
    {
        static $cache = [];
        if (isset($cache[$day])) return $cache[$day];
        $db->prepare('INSERT OR IGNORE INTO salts(day, salt) VALUES(?, ?)')->execute([$day, bin2hex(random_bytes(32))]);
        $st = $db->prepare('SELECT salt FROM salts WHERE day = ?');
        $st->execute([$day]);
        return $cache[$day] = (string)$st->fetchColumn();
    }

    private function touchSite(array $site): void
    {
        if ((int)($site['last_event_at'] ?? 0) < $this->now - 60) {
            $this->db->prepare('UPDATE websites SET last_event_at = ? WHERE id = ?')->execute([$this->now, $site['id']]);
        }
    }

    public static function buildPath(string $path, array $query, string $keepParams): string
    {
        $path = '/' . ltrim($path, '/');
        $dec = rawurldecode($path);
        if (mb_check_encoding($dec, 'UTF-8') && !preg_match('~[\x00-\x1f]~', $dec)) $path = $dec; // readable Arabic/French slugs
        $keep = array_filter(array_map('trim', explode(',', $keepParams)));
        $kept = [];
        foreach ($keep as $k) if (isset($query[$k]) && is_string($query[$k])) $kept[$k] = $query[$k];
        if ($kept) $path .= '?' . http_build_query($kept);
        return mb_substr($path, 0, 500);
    }

    private static function cleanId(mixed $id): ?string
    {
        return is_string($id) && preg_match('~^[A-Za-z0-9_-]{8,64}$~', $id) ? $id : null;
    }

    private static function cleanName(mixed $n): ?string
    {
        if (!is_string($n)) return null;
        $n = trim(preg_replace('~[\x00-\x1f]~', '', $n));
        if ($n === '' || strcasecmp($n, 'pageview') === 0) return null;
        return mb_substr($n, 0, 100);
    }

    /** @return array|null|false  false = invalid */
    private static function cleanProps(mixed $p): array|null|false
    {
        if ($p === null || $p === [] || $p === '') return null;
        if (!is_array($p) || array_is_list($p)) return false;
        $out = [];
        foreach ($p as $k => $v) {
            if (count($out) >= self::MAX_PROPS) break;
            $k = mb_substr(trim((string)$k), 0, 40);
            if ($k === '') continue;
            if (is_string($v)) $out[$k] = mb_substr($v, 0, 200);
            elseif (is_int($v) || is_float($v) || is_bool($v)) $out[$k] = $v;
            elseif ($v === null) $out[$k] = null;
            // nested arrays/objects are dropped
        }
        return $out ?: null;
    }

    public static function ipExcluded(string $ip, ?string $list = null): bool
    {
        $list ??= Db::setting('excluded_ips', '');
        if ($list === '' || $list === null) return false;
        $bin = @inet_pton($ip);
        if ($bin === false) return false;
        foreach (preg_split('~[\s,]+~', $list, -1, PREG_SPLIT_NO_EMPTY) as $rule) {
            [$net, $bits] = array_pad(explode('/', $rule, 2), 2, null);
            $nb = @inet_pton($net);
            if ($nb === false || strlen($nb) !== strlen($bin)) continue;
            $bits = $bits === null ? strlen($bin) * 8 : (int)$bits;
            $bytes = intdiv($bits, 8); $rem = $bits % 8;
            if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) continue;
            if ($rem === 0) return true;
            $mask = (0xFF << (8 - $rem)) & 0xFF;
            if ((ord($bin[$bytes]) & $mask) === (ord($nb[$bytes]) & $mask)) return true;
        }
        return false;
    }
}
