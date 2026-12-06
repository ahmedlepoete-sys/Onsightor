<?php
declare(strict_types=1);

/**
 * Goals: an event (optionally with one property = value) or reaching a page (path, * = wildcard).
 * Completions are computed from collected events, so a new goal also works on past data
 * (as far back as the raw-data retention).
 */
final class Goals
{
    private static array $cache = [];

    public static function all(int $siteId): array
    {
        $st = Db::get()->prepare('SELECT * FROM goals WHERE website_id = ? ORDER BY name COLLATE NOCASE');
        $st->execute([$siteId]);
        return $st->fetchAll();
    }

    public static function get(int $id, int $siteId): ?array
    {
        $k = "$siteId:$id";
        if (!array_key_exists($k, self::$cache)) {
            $st = Db::get()->prepare('SELECT * FROM goals WHERE id = ? AND website_id = ?');
            $st->execute([$id, $siteId]);
            self::$cache[$k] = $st->fetch() ?: null;
        }
        return self::$cache[$k];
    }

    /** @return string|null error message */
    public static function create(int $siteId, string $name, string $type, string $match, string $propKey = '', string $propValue = ''): ?string
    {
        $name = trim($name); $match = trim($match); $propKey = trim($propKey); $propValue = trim($propValue);
        if ($name === '' || mb_strlen($name) > 80) return 'Give the goal a name (max 80 characters).';
        if (!in_array($type, ['event', 'page'], true)) return 'Choose a goal type.';
        if ($match === '' || mb_strlen($match) > 300) return $type === 'page' ? 'Enter a page path, e.g. /thank-you' : 'Enter the event name, e.g. signup';
        if ($type === 'page') {
            if ($match[0] !== '/' && $match[0] !== '*') $match = '/' . $match;
            $propKey = $propValue = '';
        }
        if ($propKey !== '' && !preg_match('~^[\w.\- ]{1,40}$~u', $propKey)) return 'Property names may only contain letters, digits, spaces, dots, dashes and underscores.';
        Db::get()->prepare('INSERT INTO goals(website_id, name, type, match, prop_key, prop_value, created_at) VALUES(?,?,?,?,?,?,?)')
            ->execute([$siteId, $name, $type, $match, $propKey ?: null, $propKey !== '' ? $propValue : null, time()]);
        return null;
    }

    public static function delete(int $id, int $siteId): void
    {
        Db::get()->prepare('DELETE FROM goals WHERE id = ? AND website_id = ?')->execute([$id, $siteId]);
        (new Aggregator())->dropGoal($siteId, $id);
        unset(self::$cache["$siteId:$id"]);
    }

    /** Convert a path with * wildcards to an SQLite GLOB pattern (other GLOB characters are literal). */
    public static function glob(string $pattern): string
    {
        return preg_replace_callback('~[\[\]?]~', fn($m) => '[' . $m[0] . ']', $pattern);
    }

    /** SQL condition on the events table that matches completions of this goal. */
    public static function condition(array $g): array
    {
        if ($g['type'] === 'page') {
            return ["name = 'pageview' AND path GLOB ?", [self::glob($g['match'])]];
        }
        $sql = 'name = ?'; $p = [$g['match']];
        if (!empty($g['prop_key'])) {
            $sql .= ' AND CAST(json_extract(props, ?) AS TEXT) = ?';
            $p[] = '$."' . str_replace('"', '', $g['prop_key']) . '"';
            $p[] = (string)$g['prop_value'];
        }
        return [$sql, $p];
    }

    /** Same rule as condition(), evaluated in PHP for one event row (visits log badges). */
    public static function matches(array $g, array $e): bool
    {
        if ($g['type'] === 'page') {
            if ($e['name'] !== 'pageview') return false;
            $re = '~^' . str_replace('\\*', '.*', preg_quote($g['match'], '~')) . '$~u';
            return (bool)preg_match($re, (string)$e['path']);
        }
        if ($e['name'] !== $g['match']) return false;
        if (empty($g['prop_key'])) return true;
        $props = json_decode((string)($e['props'] ?? ''), true) ?: [];
        if (!array_key_exists($g['prop_key'], $props)) return false;
        $v = $props[$g['prop_key']];
        $v = is_bool($v) ? ($v ? '1' : '0') : (string)$v;
        return $v === (string)$g['prop_value'];
    }

    public static function describe(array $g): string
    {
        if ($g['type'] === 'page') return 'Visits page ' . $g['match'];
        return 'Event “' . $g['match'] . '”' . (!empty($g['prop_key']) ? ' where ' . $g['prop_key'] . ' = ' . $g['prop_value'] : '');
    }
}
