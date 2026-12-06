<?php
declare(strict_types=1);

/**
 * Reports on Google Search Console data (gsc_rows / gsc_daily).
 * Supported filters: query, page, country, device. (Other filters don't exist in Google's data.)
 * Totals without filters come from gsc_daily (Google's own totals, including anonymised queries).
 */
final class SearchStats
{
    public const FILTERS = ['query', 'page', 'country', 'device'];
    public const DIMS = [
        'queries'      => ['query', 'query'],
        'gscpages'     => ['page', 'page'],
        'gsccountries' => ["COALESCE(country, '??')", 'country'],
        'gscdevices'   => ["COALESCE(device, '(unknown)')", 'device'],
    ];

    private array $filters;

    public function __construct(private int $siteId, private DateTimeZone $tz, array $filters = [], private ?PDO $db = null)
    {
        $this->db ??= Db::get();
        $this->filters = array_intersect_key($filters, array_flip(self::FILTERS));
    }

    public function unsupportedFilters(array $all): array
    {
        return array_diff_key($all, array_flip(self::FILTERS));
    }

    /** Range timestamps → inclusive day strings. */
    public function days(int $from, int $to): array
    {
        $a = (new DateTimeImmutable('@' . $from))->setTimezone($this->tz)->format('Y-m-d');
        $b = (new DateTimeImmutable('@' . ($to - 1)))->setTimezone($this->tz)->format('Y-m-d');
        return [$a, $b];
    }

    private function where(): array
    {
        $sql = ''; $p = [];
        foreach ($this->filters as $k => $v) {
            $col = $k === 'country' ? "COALESCE(country, '??')" : $k;
            $sql .= " AND $col = ?"; $p[] = $v;
        }
        return [$sql, $p];
    }

    public function hasData(): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM gsc_daily WHERE website_id = ? LIMIT 1');
        $st->execute([$this->siteId]);
        return (bool)$st->fetchColumn();
    }

    public function kpis(int $from, int $to): array
    {
        [$a, $b] = $this->days($from, $to);
        if ($this->filters) {
            [$w, $p] = $this->where();
            $st = $this->db->prepare("SELECT SUM(clicks) c, SUM(impressions) i, SUM(pos_sum) ps FROM gsc_rows WHERE website_id = ? AND day >= ? AND day <= ? $w");
            $st->execute([$this->siteId, $a, $b, ...$p]);
        } else {
            $st = $this->db->prepare('SELECT SUM(clicks) c, SUM(impressions) i, SUM(pos_sum) ps FROM gsc_daily WHERE website_id = ? AND day >= ? AND day <= ?');
            $st->execute([$this->siteId, $a, $b]);
        }
        $r = $st->fetch() ?: [];
        $c = (int)($r['c'] ?? 0); $i = (int)($r['i'] ?? 0);
        return ['clicks' => $c, 'impressions' => $i, 'ctr' => $i ? round($c / $i * 100, 2) : 0.0,
            'position' => $i ? round((float)$r['ps'] / $i, 1) : 0.0];
    }

    public function timeseries(int $from, int $to): array
    {
        [$a, $b] = $this->days($from, $to);
        // Stop at the last day Google has reported (it lags ~2 days), so the line doesn't fall to zero.
        $st = $this->db->prepare('SELECT MAX(day) FROM gsc_daily WHERE website_id = ?');
        $st->execute([$this->siteId]);
        $last = (string)$st->fetchColumn();
        if ($last !== '' && $last < $b && $last >= $a) $b = $last;
        [$w, $p] = $this->where();
        $table = $this->filters ? 'gsc_rows' : 'gsc_daily';
        $st = $this->db->prepare("SELECT day, SUM(clicks) c, SUM(impressions) i FROM $table WHERE website_id = ? AND day >= ? AND day <= ? $w GROUP BY day");
        $st->execute([$this->siteId, $a, $b, ...$p]);
        $map = [];
        foreach ($st->fetchAll() as $r) $map[$r['day']] = $r;
        $out = [];
        for ($d = new DateTimeImmutable($a); $d->format('Y-m-d') <= $b && count($out) < 800; $d = $d->modify('+1 day')) {
            $k = $d->format('Y-m-d');
            $out[] = ['label' => $d->format('j M'), 'visitors' => (int)($map[$k]['c'] ?? 0), 'pageviews' => (int)($map[$k]['i'] ?? 0)];
        }
        return $out;
    }

    public const SORTS = ['label', 'clicks', 'impressions', 'ctr', 'position'];

    /** ORDER BY for a whitelisted column (ties broken by clicks, impressions, label). */
    public static function orderBy(?string $sort, ?string $dir, string $default = 'clicks'): string
    {
        $sort = in_array($sort, self::SORTS, true) ? $sort : $default;
        $dir = strtolower((string)$dir) === 'asc' ? 'ASC' : (strtolower((string)$dir) === 'desc' ? 'DESC' : ($sort === 'label' || $sort === 'position' ? 'ASC' : 'DESC'));
        return "$sort $dir, clicks DESC, impressions DESC, label";
    }

    /** Rows: label, clicks, impressions, ctr (%), position */
    public function report(string $dim, int $from, int $to, int $limit = 10, string $search = '', ?string $sort = null, ?string $dir = null): array
    {
        if (!isset(self::DIMS[$dim])) throw new InvalidArgumentException('Unknown search report');
        [$col] = self::DIMS[$dim];
        [$a, $b] = $this->days($from, $to);
        [$w, $p] = $this->where();
        $limit = max(1, min(1000, $limit));
        $like = '%' . addcslashes($search, '%_\\') . '%';
        $st = $this->db->prepare("SELECT $col AS label, SUM(clicks) AS clicks, SUM(impressions) AS impressions,
                ROUND(100.0 * SUM(clicks) / MAX(SUM(impressions), 1), 1) AS ctr,
                ROUND(SUM(pos_sum) / MAX(SUM(impressions), 1), 1) AS position
            FROM gsc_rows WHERE website_id = ? AND day >= ? AND day <= ? $w
            GROUP BY label HAVING label LIKE ? ESCAPE '\\' ORDER BY " . self::orderBy($sort, $dir) . " LIMIT $limit");
        $st->execute([$this->siteId, $a, $b, ...$p, $like]);
        return $st->fetchAll();
    }

    /** Keywords ranking just off page one (positions 8–20) with impressions: easiest wins. */
    public function opportunities(int $from, int $to, int $limit = 10, ?string $sort = null, ?string $dir = null): array
    {
        [$a, $b] = $this->days($from, $to);
        [$w, $p] = $this->where();
        $st = $this->db->prepare("SELECT query AS label, SUM(clicks) AS clicks, SUM(impressions) AS impressions,
                ROUND(100.0 * SUM(clicks) / MAX(SUM(impressions), 1), 1) AS ctr, ROUND(SUM(pos_sum) / MAX(SUM(impressions), 1), 1) AS position
            FROM gsc_rows WHERE website_id = ? AND day >= ? AND day <= ? $w
            GROUP BY query HAVING position >= 8 AND position <= 20 ORDER BY " . self::orderBy($sort, $dir, 'impressions') . " LIMIT $limit");
        $st->execute([$this->siteId, $a, $b, ...$p]);
        return $st->fetchAll();
    }
}
