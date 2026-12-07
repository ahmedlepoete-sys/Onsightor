<?php
declare(strict_types=1);

/**
 * News, updates, offers and security notices from onsightor.com, shown under the bell.
 * Fetched with the daily maintenance (at most once a day), sending only the installed version and the edition
 * (free or premium). Nothing is sent back: onsightor.com never learns who read what.
 * Only plain text is kept, and links are accepted only when they point to onsightor.com.
 * A private copy (edition "full") and the demo never ask.
 */
final class Announcements
{
    public const KINDS = ['security' => 'Security', 'update' => 'Update', 'news' => 'News', 'offer' => 'Offer'];
    private const MAX = 10;

    public static function supported(): bool
    {
        return !is_demo() && edition() !== 'full' && self::url() !== '';
    }

    private static function url(): string
    {
        return (string)config('announce_url', 'https://onsightor.com/announcements');
    }

    /** Asks onsightor.com at most once a day (or now, with $force). Returns a line for the maintenance log. */
    public static function run(bool $force = false): string
    {
        if (!self::supported()) return 'announcements: off';
        if (!$force && (int)Db::setting('announce_checked', '0') > time() - 86400) return 'announcements: done recently';
        Db::setSetting('announce_checked', (string)time());
        [$code, $body] = self::get(self::url() . '?v=' . rawurlencode(APP_VERSION) . '&e=' . rawurlencode(edition()));
        $d = $code === 200 ? json_decode($body, true) : null;
        if (!is_array($d) || !isset($d['announcements']) || !is_array($d['announcements'])) return 'announcements: no answer (' . $code . ')';
        $list = self::clean($d['announcements']);
        Db::setSetting('announcements', json_encode($list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        // Forget read/dismissed marks of announcements that are gone.
        $ids = array_column($list, 'id');
        foreach (['announce_read', 'announce_dismissed'] as $k) {
            Db::setSetting($k, json_encode(array_values(array_intersect(self::ids($k), $ids))));
        }
        return 'announcements: ' . count($list);
    }

    /** Keeps only well-formed, plain-text items with onsightor.com links. */
    public static function clean(array $items): array
    {
        $out = [];
        foreach ($items as $a) {
            if (!is_array($a)) continue;
            $id = (int)($a['id'] ?? 0);
            $kind = (string)($a['kind'] ?? '');
            $title = trim(self::plain((string)($a['title'] ?? '')));
            $text = trim(self::plain((string)($a['body'] ?? '')));
            if ($id <= 0 || !isset(self::KINDS[$kind]) || $title === '') continue;
            $link = (string)($a['link'] ?? '');
            $out[] = [
                'id' => $id,
                'kind' => $kind,
                'title' => mb_substr($title, 0, 100),
                'body' => mb_substr($text, 0, 800),
                'link' => self::allowedLink($link) ? $link : '',
                'date' => preg_match('~^\d{4}-\d{2}-\d{2}$~', (string)($a['date'] ?? '')) ? (string)$a['date'] : '',
            ];
            if (count($out) >= self::MAX) break;
        }
        // Security notices first, then newest first.
        usort($out, fn($x, $y) => [(int)($x['kind'] !== 'security'), -$x['id']] <=> [(int)($y['kind'] !== 'security'), -$y['id']]);
        return $out;
    }

    private static function plain(string $s): string
    {
        // Text only: no tags, no control characters (line breaks kept).
        return (string)preg_replace('~[^\P{C}\n]~u', '', strip_tags($s));
    }

    /** https://onsightor.com/… (or www.) only. */
    public static function allowedLink(string $u): bool
    {
        if ($u === '' || strlen($u) > 300 || preg_match('~[\s"\'<>]~', $u)) return false;
        $p = parse_url($u);
        return is_array($p) && ($p['scheme'] ?? '') === 'https' && in_array(strtolower((string)($p['host'] ?? '')), ['onsightor.com', 'www.onsightor.com'], true)
            && !isset($p['user']) && !isset($p['pass']) && !isset($p['port']);
    }

    /** Announcements not dismissed here, security first (empty where announcements aren't used). */
    public static function current(): array
    {
        return self::supported() ? self::visible() : [];
    }

    /** The stored list minus dismissed ones, each with an "unread" flag. */
    public static function visible(): array
    {
        $list = json_decode((string)Db::setting('announcements', '[]'), true);
        if (!is_array($list)) return [];
        $gone = self::ids('announce_dismissed');
        $read = self::ids('announce_read');
        $out = [];
        foreach (self::clean($list) as $a) {
            if (in_array($a['id'], $gone, true)) continue;
            $a['unread'] = !in_array($a['id'], $read, true);
            $out[] = $a;
        }
        return $out;
    }

    public static function unread(): int
    {
        return count(array_filter(self::current(), fn($a) => $a['unread']));
    }

    public static function markAllRead(): void
    {
        Db::setSetting('announce_read', json_encode(array_values(array_unique(array_merge(self::ids('announce_read'), array_column(self::visible(), 'id'))))));
    }

    public static function dismiss(int $id): void
    {
        Db::setSetting('announce_dismissed', json_encode(array_values(array_unique(array_merge(self::ids('announce_dismissed'), [$id])))));
    }

    private static function ids(string $key): array
    {
        $v = json_decode((string)Db::setting($key, '[]'), true);
        return is_array($v) ? array_values(array_filter(array_map('intval', $v))) : [];
    }

    /** @return array{0:int,1:string} */
    private static function get(string $url): array
    {
        $max = 65536;
        $ua = 'Onsightor/' . APP_VERSION;
        if (function_exists('curl_init')) {
            $buf = '';
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 8,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP, CURLOPT_USERAGENT => $ua,
                CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buf, $max) {
                    $buf .= $chunk;
                    return strlen($buf) > $max ? 0 : strlen($chunk);
                }]);
            curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            return [strlen($buf) > $max ? 0 : $code, $buf];
        }
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 8, 'ignore_errors' => true, 'follow_location' => 0, 'user_agent' => $ua]]);
        $body = @file_get_contents($url, false, $ctx, 0, $max + 1);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('~\s(\d{3})\s~', $http_response_header[0], $m)) $code = (int)$m[1];
        return [is_string($body) && strlen($body) <= $max ? $code : 0, is_string($body) ? $body : ''];
    }
}
