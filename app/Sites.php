<?php
declare(strict_types=1);

final class Sites
{
    private static array $cache = [];

    public static function clearCache(): void { self::$cache = []; }

    public static function bySiteId(string $siteId): ?array
    {
        if ($siteId === '' || !preg_match('~^[A-Za-z0-9]{6,32}$~', $siteId)) return null;
        if (!array_key_exists($siteId, self::$cache)) {
            $st = Db::get()->prepare('SELECT * FROM websites WHERE site_id = ?');
            $st->execute([$siteId]);
            self::$cache[$siteId] = $st->fetch() ?: null;
        }
        return self::$cache[$siteId];
    }

    public static function byId(int $id): ?array
    {
        $st = Db::get()->prepare('SELECT * FROM websites WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public static function all(): array
    {
        return Db::get()->query('SELECT * FROM websites ORDER BY name COLLATE NOCASE')->fetchAll();
    }

    public static function normalizeDomain(string $d): string
    {
        $d = strtolower(trim($d));
        $d = preg_replace('~^[a-z]+://~', '', $d);
        $d = preg_replace('~[/:?#].*$~', '', $d);
        $d = preg_replace('~^www\.~', '', $d);
        if (function_exists('idn_to_ascii') && preg_match('~[^\x00-\x7f]~', $d)) {
            $d = idn_to_ascii($d, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $d;
        }
        return $d;
    }

    /** Host belongs to the site if it is the domain, www.domain, or any subdomain. */
    public static function hostMatches(array $site, string $host): bool
    {
        $host = preg_replace('~^www\.~', '', strtolower($host));
        $dom = $site['domain'];
        return $host === $dom || str_ends_with($host, '.' . $dom);
    }

    /**
     * The site to credit for a hit sent with $site's key from $host.
     * If the host isn't $site's but belongs to another registered website (a tracking line
     * copied from one site to another), that website is returned. Keys are public, so this
     * grants nothing a correct key wouldn't. Null when the host belongs to none of them.
     */
    public static function forHost(array $site, string $host): ?array
    {
        if ($host === '') return null;
        if (self::hostMatches($site, $host)) return $site;
        $best = null;
        foreach (self::all() as $w) {
            if (self::hostMatches($w, $host) && (!$best || strlen($w['domain']) > strlen($best['domain']))) $best = $w;
        }
        if ($best) self::$cache[$best['site_id']] = $best;
        return $best;
    }

    /** The free edition tracks up to 5 websites; premium has no limit. */
    public const FREE_LIMIT = 5;

    public static function limit(): ?int { return has_premium() ? null : self::FREE_LIMIT; }

    public static function count(): int { return (int)Db::get()->query('SELECT COUNT(*) FROM websites')->fetchColumn(); }

    public static function canAdd(): bool { $l = self::limit(); return $l === null || self::count() < $l; }

    /** @return array{0:int,1:string} [id, plain api key — shown once] */
    public static function create(string $name, string $domain, string $tz): array
    {
        if (!self::canAdd()) throw new RuntimeException('The free version tracks up to ' . self::FREE_LIMIT . ' websites.');
        $siteId = self::randomId(12);
        $key = 'sk_' . bin2hex(random_bytes(20));
        Db::get()->prepare('INSERT INTO websites(name, domain, site_id, api_key_hash, timezone, created_at) VALUES(?,?,?,?,?,?)')
            ->execute([$name, self::normalizeDomain($domain), $siteId, hash('sha256', $key), $tz, time()]);
        return [(int)Db::get()->lastInsertId(), $key];
    }

    public static function update(int $id, string $name, string $domain, string $tz, string $keepParams): void
    {
        Db::get()->prepare('UPDATE websites SET name = ?, domain = ?, timezone = ?, keep_params = ? WHERE id = ?')
            ->execute([$name, self::normalizeDomain($domain), $tz, $keepParams, $id]);
    }

    public static function setGscProperty(int $id, ?string $property): void
    {
        Db::get()->prepare('UPDATE websites SET gsc_property = ?, gsc_error = NULL, gsc_synced_until = NULL WHERE id = ?')
            ->execute([$property ?: null, $id]);
    }

    public static function regenerateKey(int $id): string
    {
        $key = 'sk_' . bin2hex(random_bytes(20));
        Db::get()->prepare('UPDATE websites SET api_key_hash = ? WHERE id = ?')->execute([hash('sha256', $key), $id]);
        return $key;
    }

    public static function delete(int $id): void
    {
        $db = Db::get();
        $db->exec('BEGIN IMMEDIATE');
        // Explicit deletes keep this fast and do not depend on cascade settings.
        $db->prepare('DELETE FROM events WHERE website_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM sessions WHERE website_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM gsc_rows WHERE website_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM gsc_daily WHERE website_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM goals WHERE website_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM annotations WHERE website_id = ?')->execute([$id]);
        ReadKeys::revoke($id);
        foreach (['agg_totals', 'agg_dims', 'agg_goals', 'agg_goal_dims'] as $t) $db->prepare("DELETE FROM $t WHERE website_id = ?")->execute([$id]);
        $db->prepare('DELETE FROM recordings WHERE website_id = ?')->execute([$id]);
        foreach (glob(APP_ROOT . '/storage/recordings/' . $id . '/*.rec') ?: [] as $f) @unlink($f);
        $db->prepare('DELETE FROM websites WHERE id = ?')->execute([$id]);
        $db->exec('COMMIT');
    }

    public static function randomId(int $len): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $s = '';
        for ($i = 0; $i < $len; $i++) $s .= $chars[random_int(0, strlen($chars) - 1)];
        return $s;
    }

    public static function validTimezone(string $tz): bool
    {
        return in_array($tz, DateTimeZone::listIdentifiers(), true);
    }
}
