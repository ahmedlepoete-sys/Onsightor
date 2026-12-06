<?php
declare(strict_types=1);

/**
 * Report queries with drill-down filters. Every query is bounded by website_id + time range.
 *
 * Metric definitions:
 *  - Visitors: distinct daily visitor hashes. Hashes rotate every UTC day, so a person visiting on
 *    3 different days counts 3 times in a multi-day range (estimate, not real people).
 *  - Pageviews: 'pageview' events.  Sessions: visits split by 30 min of inactivity.
 *  - Bounce rate: sessions with 1 pageview and no custom event / sessions with ≥1 pageview.
 *  - Visit duration: average visible (foreground) seconds per session.
 *
 * Filters (all combinable, AND):
 *   page, entry, exit, channel, source, referrer, campaign, country, city, device, browser, os, event
 * Page/city/os/event narrow sessions to "sessions that contain such an event";
 * entry/exit narrow events to "events inside sessions with that entry/exit page".
 */
final class Stats
{
    public const ACTIVE_WINDOW = 300;
    public const FILTERS = [
        'page' => 'Page', 'entry' => 'Landing page', 'exit' => 'Exit page', 'channel' => 'Channel', 'source' => 'Source',
        'referrer' => 'Referrer', 'campaign' => 'Campaign', 'country' => 'Country', 'city' => 'City',
        'device' => 'Device', 'browser' => 'Browser', 'os' => 'OS', 'event' => 'Event', 'query' => 'Search keyword', 'goal' => 'Goal',
    ];

    /** Report dimensions: type, label SQL, filter key (null = not clickable). */
    public const DIMS = [
        // pageview-based (events table)
        'pages'     => ['pv', 'path', 'page'],
        'titles'    => ['pv', "COALESCE(NULLIF(title, ''), '(no title)')", null],
        'hostnames' => ['pv', 'hostname', null],
        // visit-based breakdowns (one row per visit: fast even over long periods)
        'cities'    => ['s', 'city', 'city', 'city IS NOT NULL'],
        'devices'   => ['s', "COALESCE(device, '(unknown)')", 'device'],
        'browsers'  => ['s', "COALESCE(browser, '(unknown)')", 'browser'],
        'os'        => ['s', "COALESCE(os, '(unknown)')", 'os'],
        'screens'   => ['s', "CASE WHEN screen_w IS NULL THEN '(unknown)' WHEN screen_w < 600 THEN 'Small (<600px)'
                         WHEN screen_w < 1024 THEN 'Medium (600–1023px)' WHEN screen_w < 1440 THEN 'Large (1024–1439px)'
                         ELSE 'Extra large (≥1440px)' END", null],
        // session-based (sessions table)
        'entry'     => ['s', 'entry_path', 'entry'],
        'exit'      => ['s', 'exit_path', 'exit'],
        'channels'  => ['s', 'channel', 'channel'],
        'sources'   => ['s', "COALESCE(source, 'Direct / none')", 'source'],
        'referrers' => ['s', 'referrer_domain', 'referrer', 'referrer_domain IS NOT NULL'],
        'countries' => ['s', "COALESCE(country, '??')", 'country'],
        'ai'        => ['s', "COALESCE(source, '(unknown)')", 'source', "channel = 'ai'"],
        'search'    => ['s', "COALESCE(source, '(unknown)')", 'source', "channel = 'search'"],
        'social'    => ['s', "COALESCE(source, '(unknown)')", 'source', "channel = 'social'"],
        'campaigns' => ['s', 'utm_campaign', 'campaign', 'utm_campaign IS NOT NULL'],
        // custom events (events table, name <> pageview)
        'events'    => ['ev', 'name', 'event', "name <> 'pageview'"],
        'outbound'  => ['ev', "json_extract(props, '$.url')", null, "name = 'Outbound Link'"],
        'downloads' => ['ev', "json_extract(props, '$.url')", null, "name = 'File Download'"],
        'notfound'  => ['ev', 'path', 'page', "name = '404'"],
    ];

    private array $filters = [];

    public function __construct(private int $siteId, private ?PDO $db = null, array $filters = [])
    {
        $this->db ??= Db::get();
        $this->filters = self::cleanFilters($filters);
    }

    public static function cleanFilters(mixed $f): array
    {
        $out = [];
        if (!is_array($f)) return $out;
        foreach (self::FILTERS as $k => $_) {
            if (isset($f[$k]) && is_string($f[$k]) && $f[$k] !== '') $out[$k] = mb_substr($f[$k], 0, 500);
        }
        return $out;
    }

    public function filters(): array { return $this->filters; }

    private function all(string $sql, array $params): array
    {
        $st = $this->db->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    private function one(string $sql, array $params): array
    {
        $st = $this->db->prepare($sql);
        $st->execute($params);
        return $st->fetch() ?: [];
    }

    // ------------------------------------------------------------ filter SQL

    /** WHERE fragment for the events table. */
    private function eventWhere(int $f, int $t): array
    {
        $sql = ''; $p = [];
        foreach ($this->filters as $k => $v) {
            switch ($k) {
                case 'page': case 'city': case 'device': case 'browser': case 'os': case 'channel': case 'campaign':
                    $col = ['page' => 'path', 'campaign' => 'utm_campaign'][$k] ?? $k;
                    $sql .= " AND $col = ?"; $p[] = $v; break;
                case 'source':   $sql .= " AND COALESCE(source, 'Direct / none') = ?"; $p[] = $v; break;
                case 'country':  $sql .= " AND COALESCE(country, '??') = ?"; $p[] = $v; break;
                case 'referrer': $sql .= ' AND session_id IN (SELECT session_id FROM sessions WHERE website_id = ? AND referrer_domain = ? AND started_at >= ? AND started_at < ?)';
                    array_push($p, $this->siteId, $v, $f - 86400, $t); break;
                case 'entry': case 'exit':
                    $sql .= " AND session_id IN (SELECT session_id FROM sessions WHERE website_id = ? AND {$k}_path = ? AND started_at >= ? AND started_at < ?)";
                    array_push($p, $this->siteId, $v, $f - 86400, $t); break;
                case 'event':
                    $sql .= ' AND session_id IN (SELECT session_id FROM events WHERE website_id = ? AND name = ? AND ts >= ? AND ts < ?)';
                    array_push($p, $this->siteId, $v, $f, $t + 1800); break;
                case 'goal':
                    if ($g = Goals::get((int)$v, $this->siteId)) {
                        [$gc, $gp] = Goals::condition($g);
                        $sql .= " AND session_id IN (SELECT session_id FROM events WHERE website_id = ? AND ts >= ? AND ts < ? AND $gc)";
                        array_push($p, $this->siteId, $f, $t + 1800, ...$gp);
                    }
                    break;
            }
        }
        return [$sql, $p];
    }

    /** WHERE fragment for the sessions table. */
    private function sessionWhere(int $f, int $t): array
    {
        $sql = ''; $p = [];
        $sub = function (string $cond, string $v) use (&$sql, &$p, $f, $t) {
            $sql .= " AND session_id IN (SELECT session_id FROM events WHERE website_id = ? AND $cond AND ts >= ? AND ts < ?)";
            array_push($p, $this->siteId, $v, $f, $t + 1800);
        };
        foreach ($this->filters as $k => $v) {
            switch ($k) {
                case 'entry': case 'exit': $sql .= " AND {$k}_path = ?"; $p[] = $v; break;
                case 'channel': case 'device': case 'browser': case 'os': case 'city': $sql .= " AND $k = ?"; $p[] = $v; break;
                case 'campaign': $sql .= ' AND utm_campaign = ?'; $p[] = $v; break;
                case 'referrer': $sql .= ' AND referrer_domain = ?'; $p[] = $v; break;
                case 'source':   $sql .= " AND COALESCE(source, 'Direct / none') = ?"; $p[] = $v; break;
                case 'country':  $sql .= " AND COALESCE(country, '??') = ?"; $p[] = $v; break;
                case 'page':  $sub("name = 'pageview' AND path = ?", $v); break;
                case 'event': $sub('name = ?', $v); break;
                case 'goal':
                    if ($g = Goals::get((int)$v, $this->siteId)) {
                        [$gc, $gp] = Goals::condition($g);
                        $sql .= " AND session_id IN (SELECT session_id FROM events WHERE website_id = ? AND ts >= ? AND ts < ? AND $gc)";
                        array_push($p, $this->siteId, $f, $t + 1800, ...$gp);
                    }
                    break;
            }
        }
        return [$sql, $p];
    }

    // ------------------------------------------------------------ reports

    // ------------------------------------------------------------ daily summaries (see Aggregator)

    private ?array $siteRow = null;

    private function site(): array
    {
        if ($this->siteRow === null) {
            $st = $this->db->prepare('SELECT timezone, agg_tz, agg_from, agg_to FROM websites WHERE id = ?');
            $st->execute([$this->siteId]);
            $this->siteRow = $st->fetch() ?: ['timezone' => 'UTC', 'agg_tz' => null, 'agg_from' => null, 'agg_to' => null];
        }
        return $this->siteRow;
    }

    public static bool $useSummaries = true;   // tests switch this off to compare with raw results

    /**
     * Which part of [f, t) can be read from daily summaries.
     * @return array{a:string,b:string,rawFrom:int}|null  summary days a..b (local), then raw data from rawFrom to t
     */
    private function plan(int $f, int $t): ?array
    {
        if (!self::$useSummaries || $this->filters) return null;
        $s = $this->site();
        if (empty($s['agg_to']) || ($s['agg_tz'] ?? '') !== $s['timezone']) return null;
        $tz = new DateTimeZone($s['timezone']);
        $start = (new DateTimeImmutable('@' . $f))->setTimezone($tz);
        if ($start->format('H:i:s') !== '00:00:00') return null;          // only whole local days
        $a = $start->format('Y-m-d');
        $last = (new DateTimeImmutable('@' . ($t - 1)))->setTimezone($tz)->format('Y-m-d');
        if ($a < $s['agg_from']) return null;                              // older days not summarised yet
        $b = min($last, $s['agg_to']);
        if ($b < $a) return null;
        $rawFrom = (new DateTimeImmutable($b . ' 00:00:00', $tz))->modify('+1 day')->getTimestamp();
        return ['a' => $a, 'b' => $b, 'rawFrom' => min($rawFrom, $t)];
    }

    /** Local-midnight timestamp of each day a..b. @return array<string,int> */
    private function dayStarts(string $a, string $b): array
    {
        $tz = new DateTimeZone($this->site()['timezone']);
        $out = [];
        for ($d = new DateTimeImmutable($a . ' 00:00:00', $tz); $d->format('Y-m-d') <= $b; $d = $d->modify('+1 day')) $out[$d->format('Y-m-d')] = $d->getTimestamp();
        return $out;
    }

    // ------------------------------------------------------------ reports

    /** Additive totals (raw data, respecting filters). */
    private function rawTotals(int $from, int $to): array
    {
        if ($from >= $to) return ['visitors' => 0, 'pageviews' => 0, 'sessions' => 0, 'bounces' => 0, 'pv_sum' => 0, 'duration_sum' => 0, 's25' => 0, 's50' => 0, 's75' => 0, 's100' => 0];
        [$ew, $ep] = $this->eventWhere($from, $to);
        [$sw, $sp] = $this->sessionWhere($from, $to);
        $e = $this->one("SELECT COUNT(DISTINCT CASE WHEN visitor_id <> 'server' THEN visitor_id END) AS visitors, SUM(name = 'pageview') AS pageviews,
                SUM(name = 'pageview' AND scroll >= 25) AS s25, SUM(name = 'pageview' AND scroll >= 50) AS s50,
                SUM(name = 'pageview' AND scroll >= 75) AS s75, SUM(name = 'pageview' AND scroll >= 100) AS s100
            FROM events WHERE website_id = ? AND ts >= ? AND ts < ? $ew", [$this->siteId, $from, $to, ...$ep]);
        $s = $this->one("SELECT COUNT(*) AS sessions, SUM(CASE WHEN pageviews = 1 AND events = 0 THEN 1 ELSE 0 END) AS bounces,
                SUM(pageviews) AS pv_sum, SUM(duration) AS duration_sum
            FROM sessions WHERE website_id = ? AND started_at >= ? AND started_at < ? AND pageviews > 0 $sw", [$this->siteId, $from, $to, ...$sp]);
        return array_map('intval', [
            'visitors' => $e['visitors'] ?? 0, 'pageviews' => $e['pageviews'] ?? 0, 's25' => $e['s25'] ?? 0, 's50' => $e['s50'] ?? 0,
            's75' => $e['s75'] ?? 0, 's100' => $e['s100'] ?? 0, 'sessions' => $s['sessions'] ?? 0, 'bounces' => $s['bounces'] ?? 0,
            'pv_sum' => $s['pv_sum'] ?? 0, 'duration_sum' => $s['duration_sum'] ?? 0,
        ]);
    }

    /** Totals from summaries + raw data for the rest of the range. */
    private function totals(int $from, int $to): array
    {
        $plan = $this->plan($from, $to);
        if (!$plan) return $this->rawTotals($from, $to);
        $agg = $this->one('SELECT SUM(visitors) visitors, SUM(pageviews) pageviews, SUM(sessions) sessions, SUM(bounces) bounces,
                SUM(pv_sum) pv_sum, SUM(duration_sum) duration_sum, SUM(s25) s25, SUM(s50) s50, SUM(s75) s75, SUM(s100) s100
            FROM agg_totals WHERE website_id = ? AND day >= ? AND day <= ?', [$this->siteId, $plan['a'], $plan['b']]);
        $raw = $this->rawTotals($plan['rawFrom'], $to);
        $out = [];
        foreach ($raw as $k => $v) $out[$k] = $v + (int)($agg[$k] ?? 0);
        return $out;
    }

    public function kpis(int $from, int $to): array
    {
        $x = $this->totals($from, $to);
        $sessions = $x['sessions'];
        return [
            'visitors'          => $x['visitors'],
            'pageviews'         => $x['pageviews'],
            'sessions'          => $sessions,
            'bounce_rate'       => $sessions ? round(100 * $x['bounces'] / $sessions, 1) : 0.0,
            'avg_duration'      => $sessions ? (int)round($x['duration_sum'] / $sessions) : 0,
            'pages_per_session' => $sessions ? round($x['pv_sum'] / $sessions, 2) : 0.0,
        ];
    }

    /** Raw per-bucket visitors/pageviews, only counting events at or after $minTs. */
    private function rawSeries(array $buckets, int $minTs = 0): array
    {
        $values = []; $params = [];
        foreach ($buckets as $i => [, $a, $b]) { $values[] = '(?,?,?)'; array_push($params, $i, $a, $b); }
        $from = max($buckets[0][1], $minTs); $to = end($buckets)[2];
        $map = [];
        if ($from < $to) {
            [$ew, $ep] = $this->eventWhere($from, $to);
            foreach ($this->all('WITH b(i, s, e) AS (VALUES ' . implode(',', $values) . "),
                ev AS (SELECT id, visitor_id, ts FROM events WHERE website_id = ? AND name = 'pageview' AND ts >= ? AND ts < ? $ew)
                SELECT b.i, COUNT(DISTINCT ev.visitor_id) AS visitors, COUNT(ev.id) AS pageviews
                FROM b JOIN ev ON ev.ts >= b.s AND ev.ts < b.e GROUP BY b.i", [...$params, $this->siteId, $from, $to, ...$ep]) as $r) {
                $map[(int)$r['i']] = $r;
            }
        }
        return $map;
    }

    /** @param array $buckets from Range::buckets() */
    public function timeseries(array $buckets): array
    {
        if (!$buckets) return [];
        $from = $buckets[0][1]; $to = end($buckets)[2];
        $plan = (end($buckets)[2] - $buckets[0][1]) > 2 * 86400 ? $this->plan($from, $to) : null;   // hourly charts stay live
        $map = $this->rawSeries($buckets, $plan['rawFrom'] ?? 0);
        if ($plan) {
            $starts = $this->dayStarts($plan['a'], $plan['b']);
            foreach ($this->all('SELECT day, visitors, pageviews FROM agg_totals WHERE website_id = ? AND day >= ? AND day <= ?', [$this->siteId, $plan['a'], $plan['b']]) as $r) {
                $ts = $starts[$r['day']] ?? null;
                if ($ts === null) continue;
                foreach ($buckets as $i => [, $a, $b]) {
                    if ($ts >= $a && $ts < $b) {
                        $map[$i]['visitors'] = (int)($map[$i]['visitors'] ?? 0) + (int)$r['visitors'];
                        $map[$i]['pageviews'] = (int)($map[$i]['pageviews'] ?? 0) + (int)$r['pageviews'];
                        break;
                    }
                }
            }
        }
        $out = [];
        foreach ($buckets as $i => [$label]) {
            $out[] = ['label' => $label, 'visitors' => (int)($map[$i]['visitors'] ?? 0), 'pageviews' => (int)($map[$i]['pageviews'] ?? 0)];
        }
        return $out;
    }

    /** Sortable columns per report type (first = default). */
    public const SORTS = [
        's'  => ['sessions', 'visitors', 'actions', 'apv', 'duration', 'bounce_rate', 'pps', 'label'],
        'pv' => ['visitors', 'pageviews', 'unique_pv', 'scroll', 'engaged', 'label'],
        'ev' => ['events', 'visitors', 'conv', 'label'],
    ];

    /** Additive columns per report type (summed when merging summaries and live data). */
    public const SUM_COLS = [
        's'  => ['sessions', 'visitors', 'actions', 'bounces', 'duration_sum', 'pv_sum'],
        'pv' => ['pageviews', 'visitors', 'unique_pv', 'scroll_sum', 'engaged_sum'],
        'ev' => ['events', 'visitors'],
    ];

    /** Raw grouped rows with additive columns, for [f, t). @return array{0:string,1:array} */
    public function rawGroupedSql(string $dim, int $f, int $t): array
    {
        [$type, $col, , $extra] = self::DIMS[$dim] + [3 => null];
        $extra = $extra ? " AND $extra" : '';
        if ($type === 's') {
            [$w, $p] = $this->sessionWhere($f, $t);
            return ["SELECT $col AS label, COUNT(*) AS sessions, COUNT(DISTINCT visitor_id) AS visitors, SUM(pageviews + events) AS actions,
                    SUM(CASE WHEN pageviews = 1 AND events = 0 THEN 1 ELSE 0 END) AS bounces, SUM(duration) AS duration_sum, SUM(pageviews) AS pv_sum
                FROM sessions WHERE website_id = ? AND started_at >= ? AND started_at < ? AND pageviews > 0 $extra $w GROUP BY 1",
                [$this->siteId, $f, $t, ...$p]];
        }
        [$w, $p] = $this->eventWhere($f, $t);
        if ($type === 'pv') {
            return ["SELECT $col AS label, COUNT(*) AS pageviews, COUNT(DISTINCT visitor_id) AS visitors, COUNT(DISTINCT session_id) AS unique_pv,
                    SUM(scroll) AS scroll_sum, SUM(engaged) AS engaged_sum
                FROM events WHERE website_id = ? AND name = 'pageview' AND ts >= ? AND ts < ? $extra $w GROUP BY 1", [$this->siteId, $f, $t, ...$p]];
        }
        return ["SELECT COALESCE($col, '(none)') AS label, COUNT(*) AS events, COUNT(DISTINCT visitor_id) AS visitors
            FROM events WHERE website_id = ? AND ts >= ? AND ts < ? $extra $w GROUP BY 1", [$this->siteId, $f, $t, ...$p]];
    }

    /** Merged (summaries + live) grouped SELECT with final metrics, without ORDER/LIMIT. */
    private function reportSql(string $dim, int $f, int $t, string $search): array
    {
        if (!isset(self::DIMS[$dim])) throw new InvalidArgumentException('Unknown report');
        $type = self::DIMS[$dim][0];
        $cols = self::SUM_COLS[$type];
        $plan = $this->plan($f, $t);
        $parts = []; $params = [];
        if ($plan) {
            $parts[] = 'SELECT label, ' . implode(', ', $cols) . ' FROM agg_dims WHERE website_id = ? AND dim = ? AND day >= ? AND day <= ?';
            array_push($params, $this->siteId, $dim, $plan['a'], $plan['b']);
            if ($plan['rawFrom'] < $t) { [$rs, $rp] = $this->rawGroupedSql($dim, $plan['rawFrom'], $t); $parts[] = $rs; array_push($params, ...$rp); }
        } else {
            [$rs, $rp] = $this->rawGroupedSql($dim, $f, $t); $parts[] = $rs; array_push($params, ...$rp);
        }
        $inner = implode(' UNION ALL ', array_map(fn($x) => "SELECT * FROM ($x)", $parts));
        $sel = match ($type) {
            's'  => 'SUM(sessions) AS sessions, SUM(visitors) AS visitors, SUM(actions) AS actions, ROUND(1.0 * SUM(actions) / SUM(sessions), 1) AS apv,
                     ROUND(100.0 * SUM(bounces) / SUM(sessions), 1) AS bounce_rate, ROUND(1.0 * SUM(duration_sum) / SUM(sessions)) AS duration,
                     ROUND(1.0 * SUM(pv_sum) / SUM(sessions), 1) AS pps',
            'pv' => 'SUM(pageviews) AS pageviews, SUM(visitors) AS visitors, SUM(unique_pv) AS unique_pv,
                     ROUND(1.0 * SUM(scroll_sum) / SUM(pageviews)) AS scroll, ROUND(1.0 * SUM(engaged_sum) / SUM(pageviews)) AS engaged',
            default => 'SUM(events) AS events, SUM(visitors) AS visitors, SUM(visitors) AS conv',
        };
        $params[] = '%' . addcslashes($search, '%_\\') . '%';
        return ["SELECT label, $sel FROM ($inner) GROUP BY label HAVING label LIKE ? ESCAPE '\\'", $params, $type];
    }

    /**
     * Grouped report for one dimension (see DIMS), sortable and pageable.
     * s rows: sessions, visitors, actions, apv, duration, bounce_rate, pps · pv rows: pageviews, visitors, unique_pv,
     * scroll, engaged · ev rows: events, visitors, conv (% of all visitors).
     */
    public function report(string $dim, int $f, int $t, int $limit = 10, string $search = '', ?string $sort = null, string $dir = 'desc', int $offset = 0): array
    {
        [$sql, $params, $type] = $this->reportSql($dim, $f, $t, $search);
        $sort = in_array($sort, self::SORTS[$type], true) ? $sort : self::SORTS[$type][0];
        $dir = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
        $second = $sort === 'label' ? self::SORTS[$type][0] . ' DESC' : 'label ASC';
        $limit = max(1, min(1000, $limit));
        $offset = max(0, $offset);
        $rows = $this->all("$sql ORDER BY $sort $dir, $second LIMIT $limit OFFSET $offset", $params);
        if ($rows && $type === 'ev') {   // conversion rate = visitors who did it / all visitors (with the same filters)
            $total = max(1, $this->kpis($f, $t)['visitors']);
            foreach ($rows as &$r) $r['conv'] = round($r['visitors'] / $total * 100, 1);
            unset($r);
        }
        return $rows;
    }

    /** Number of rows a report has (for pagination). */
    public function reportCount(string $dim, int $f, int $t, string $search = ''): int
    {
        [$sql, $params] = $this->reportSql($dim, $f, $t, $search);
        return (int)$this->one("SELECT COUNT(*) AS n FROM ($sql)", $params)['n'];
    }

    // ------------------------------------------------------------ visits log

    /**
     * Visits log: one row per visitor — their latest visit in the period (with the active filters); the most recently active first,
     * like Matomo, so a visitor who comes back (new visit or the same one continuing) moves to the top.
     * Their other visits are shown inside the card (see pastVisits); statistics are not affected.
     */
    public function visits(int $f, int $t, int $limit = 50, int $offset = 0): array
    {
        [$w, $p] = $this->sessionWhere($f, $t);
        $limit = max(1, min(500, $limit)); $offset = max(0, $offset);
        return $this->all("SELECT * FROM (
                SELECT s.*, ROW_NUMBER() OVER (PARTITION BY s.visitor_id ORDER BY s.started_at DESC, s.id DESC) AS rn
                FROM sessions s WHERE website_id = ? AND started_at >= ? AND started_at < ? AND (pageviews > 0 OR events > 0) $w)
            WHERE rn = 1 ORDER BY last_activity DESC, id DESC LIMIT $limit OFFSET $offset", [$this->siteId, $f, $t, ...$p]);
    }

    /** Number of visitors in the log (one card each). */
    public function visitsCount(int $f, int $t): int
    {
        [$w, $p] = $this->sessionWhere($f, $t);
        return (int)$this->one("SELECT COUNT(DISTINCT visitor_id) AS n FROM sessions WHERE website_id = ? AND started_at >= ? AND started_at < ? AND (pageviews > 0 OR events > 0) $w",
            [$this->siteId, $f, $t, ...$p])['n'];
    }

    /** Every other visit (any date) of these visitors, newest first. @return array<string,array> visitor_id => sessions */
    public function pastVisits(array $latest, int $perVisitor = 30): array
    {
        $out = [];
        $ids = array_values(array_unique(array_column($latest, 'visitor_id')));
        if (!$ids) return [];
        $skip = array_flip(array_column($latest, 'session_id'));
        foreach (array_chunk($ids, 300) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->all("SELECT * FROM (SELECT s.*, ROW_NUMBER() OVER (PARTITION BY visitor_id ORDER BY started_at DESC) rn FROM sessions s
                    WHERE website_id = ? AND visitor_id IN ($in) AND (pageviews > 0 OR events > 0)) WHERE rn <= " . ($perVisitor + 1) . " ORDER BY started_at DESC",
                    [$this->siteId, ...$chunk]) as $s) {
                if (isset($skip[$s['session_id']])) continue;
                $out[$s['visitor_id']][] = $s;
            }
        }
        foreach ($out as $k => $list) $out[$k] = array_slice($list, 0, $perVisitor);
        return $out;
    }

    /** All events of the given sessions, grouped by session, in order. @return array<string,array> */
    public function sessionEvents(array $sessionIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($sessionIds)), 400) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->all("SELECT session_id, name, ts, path, title, hostname, os, city, country, screen_w, engaged, scroll, props
                    FROM events WHERE website_id = ? AND session_id IN ($in) ORDER BY ts, id", [$this->siteId, ...$chunk]) as $e) {
                $out[$e['session_id']][] = $e;
            }
        }
        return $out;
    }

    /** Visitor profile: every visit of one visitor (across days when the browser ID is available). */
    public function visitorSessions(string $visitorId): array
    {
        return $this->all('SELECT * FROM sessions WHERE website_id = ? AND visitor_id = ? AND (pageviews > 0 OR events > 0) ORDER BY started_at DESC LIMIT 500', [$this->siteId, $visitorId]);
    }

    /** How many visits each visitor hash has (for "N visits today" links). @return array<string,int> */
    public function visitCounts(array $visitorIds): array
    {
        if (!$visitorIds) return [];
        $visitorIds = array_values(array_unique($visitorIds));
        $in = implode(',', array_fill(0, count($visitorIds), '?'));
        $out = [];
        foreach ($this->all("SELECT visitor_id, COUNT(*) AS n FROM sessions WHERE website_id = ? AND visitor_id IN ($in) GROUP BY visitor_id", [$this->siteId, ...$visitorIds]) as $r) {
            $out[$r['visitor_id']] = (int)$r['n'];
        }
        return $out;
    }

    public function campaigns(int $f, int $t, int $l = 10, string $search = ''): array
    {
        [$w, $p] = $this->eventWhere($f, $t);
        $like = '%' . addcslashes($search, '%_\\') . '%';
        return $this->all("SELECT utm_campaign AS label, COALESCE(utm_source, '') AS utm_source, COALESCE(utm_medium, '') AS utm_medium,
                COUNT(DISTINCT session_id) AS sessions, COUNT(DISTINCT visitor_id) AS visitors, COUNT(*) AS pageviews
            FROM events WHERE website_id = ? AND name = 'pageview' AND ts >= ? AND ts < ? AND utm_campaign IS NOT NULL $w
            GROUP BY utm_campaign, utm_source, utm_medium HAVING label LIKE ? ESCAPE '\\' ORDER BY sessions DESC LIMIT $l",
            [$this->siteId, $f, $t, ...$p, $like]);
    }

    public function scrollDepth(int $f, int $t): array
    {
        $x = $this->totals($f, $t);
        return ['total' => $x['pageviews'], 's25' => $x['s25'], 's50' => $x['s50'], 's75' => $x['s75'], 's100' => $x['s100']];
    }

    // Backwards-compatible shortcuts (used by tests and older views)
    public function topPages(int $f, int $t, int $l = 10): array  { return $this->report('pages', $f, $t, $l); }
    public function entryPages(int $f, int $t, int $l = 10): array { return $this->report('entry', $f, $t, $l); }
    public function exitPages(int $f, int $t, int $l = 10): array  { return $this->report('exit', $f, $t, $l); }
    public function channels(int $f, int $t): array                { return $this->report('channels', $f, $t); }
    public function sources(int $f, int $t, int $l = 10): array    { return $this->report('sources', $f, $t, $l); }
    public function referrers(int $f, int $t, int $l = 10): array  { return $this->report('referrers', $f, $t, $l); }
    public function countries(int $f, int $t, int $l = 250): array { return $this->report('countries', $f, $t, $l); }
    public function customEvents(int $f, int $t, int $l = 15): array { return $this->report('events', $f, $t, $l); }

    // ------------------------------------------------------------ goals

    public const GOAL_DIMS = ['channels', 'sources', 'entry', 'campaigns', 'countries', 'ai'];

    private function goalPlan(array $goal, int $f, int $t): ?array
    {
        return !empty($goal['agg_ok']) ? $this->plan($f, $t) : null;
    }

    private function rawGoalCounts(array $goal, int $f, int $t): array
    {
        if ($f >= $t) return ['completions' => 0, 'sessions' => 0, 'visitors' => 0];
        [$gc, $gp] = Goals::condition($goal);
        [$ew, $ep] = $this->eventWhere($f, $t);
        $e = $this->one("SELECT COUNT(*) AS completions, COUNT(DISTINCT session_id) AS sessions, COUNT(DISTINCT visitor_id) AS visitors
            FROM events WHERE website_id = ? AND ts >= ? AND ts < ? AND $gc $ew", [$this->siteId, $f, $t, ...$gp, ...$ep]);
        return array_map('intval', ['completions' => $e['completions'] ?? 0, 'sessions' => $e['sessions'] ?? 0, 'visitors' => $e['visitors'] ?? 0]);
    }

    /** Completions, converting sessions/visitors and conversion rate (converting sessions ÷ sessions). */
    public function goalSummary(array $goal, int $f, int $t): array
    {
        $plan = $this->goalPlan($goal, $f, $t);
        $c = $this->rawGoalCounts($goal, $plan['rawFrom'] ?? $f, $t);
        if ($plan) {
            $agg = $this->one('SELECT SUM(completions) c, SUM(conversions) s, SUM(visitors) v FROM agg_goals WHERE website_id = ? AND goal_id = ? AND day >= ? AND day <= ?',
                [$this->siteId, $goal['id'], $plan['a'], $plan['b']]);
            $c['completions'] += (int)($agg['c'] ?? 0); $c['sessions'] += (int)($agg['s'] ?? 0); $c['visitors'] += (int)($agg['v'] ?? 0);
        }
        $total = $this->kpis($f, $t)['sessions'];
        return ['completions' => $c['completions'], 'conversions' => $c['sessions'], 'visitors' => $c['visitors'],
            'sessions' => $total, 'rate' => $total ? round($c['sessions'] / $total * 100, 2) : 0.0];
    }

    /** Raw: label, sessions, conversions for a visit dimension. */
    private function rawGoalBreakdownSql(array $goal, string $dim, int $f, int $t): array
    {
        [, $col, , $extra] = self::DIMS[$dim] + [3 => null];
        $extra = $extra ? " AND $extra" : '';
        [$gc, $gp] = Goals::condition($goal);
        [$w, $p] = $this->sessionWhere($f, $t);
        return ["SELECT $col AS label, COUNT(*) AS sessions,
                SUM(CASE WHEN session_id IN (SELECT session_id FROM events WHERE website_id = ? AND ts >= ? AND ts < ? AND $gc) THEN 1 ELSE 0 END) AS conversions
            FROM sessions WHERE website_id = ? AND started_at >= ? AND started_at < ? AND pageviews > 0 $extra $w GROUP BY 1",
            [$this->siteId, $f, $t + 1800, ...$gp, $this->siteId, $f, $t, ...$p]];
    }

    /** Visit-dimension breakdown with conversions and conversion rate per row. */
    public function goalBreakdown(array $goal, string $dim, int $f, int $t, int $limit = 10): array
    {
        if (!isset(self::DIMS[$dim]) || self::DIMS[$dim][0] !== 's') throw new InvalidArgumentException('Goal breakdowns use visit dimensions');
        $limit = max(1, min(500, $limit));
        $plan = in_array($dim, self::GOAL_DIMS, true) ? $this->goalPlan($goal, $f, $t) : null;
        $parts = []; $params = [];
        if ($plan) {
            $parts[] = 'SELECT label, sessions, 0 AS conversions FROM agg_dims WHERE website_id = ? AND dim = ? AND day >= ? AND day <= ?';
            array_push($params, $this->siteId, $dim, $plan['a'], $plan['b']);
            $parts[] = 'SELECT label, 0 AS sessions, conversions FROM agg_goal_dims WHERE website_id = ? AND goal_id = ? AND dim = ? AND day >= ? AND day <= ?';
            array_push($params, $this->siteId, $goal['id'], $dim, $plan['a'], $plan['b']);
            if ($plan['rawFrom'] < $t) { [$rs, $rp] = $this->rawGoalBreakdownSql($goal, $dim, $plan['rawFrom'], $t); $parts[] = $rs; array_push($params, ...$rp); }
        } else {
            [$rs, $rp] = $this->rawGoalBreakdownSql($goal, $dim, $f, $t); $parts[] = $rs; array_push($params, ...$rp);
        }
        $inner = implode(' UNION ALL ', array_map(fn($x) => "SELECT * FROM ($x)", $parts));
        return $this->all("SELECT label, SUM(sessions) AS sessions, SUM(conversions) AS conversions FROM ($inner)
            GROUP BY label HAVING SUM(conversions) > 0 ORDER BY conversions DESC, sessions DESC LIMIT $limit", $params);
    }

    /** Per bucket: conversions (in 'visitors') and sessions (in 'pageviews') — fits View::chart. */
    public function goalSeries(array $goal, array $buckets): array
    {
        if (!$buckets) return [];
        $from = $buckets[0][1]; $to = end($buckets)[2];
        $plan = ($to - $from) > 2 * 86400 ? $this->goalPlan($goal, $from, $to) : null;
        $minTs = $plan['rawFrom'] ?? $from;
        [$gc, $gp] = Goals::condition($goal);
        $values = []; $params = [];
        foreach ($buckets as $i => [, $a, $b]) { $values[] = '(?,?,?)'; array_push($params, $i, $a, $b); }
        $map = [];
        if ($minTs < $to) {
            [$sw, $sp] = $this->sessionWhere($minTs, $to);
            foreach ($this->all('WITH b(i, s, e) AS (VALUES ' . implode(',', $values) . "),
                conv AS (SELECT DISTINCT session_id FROM events WHERE website_id = ? AND ts >= ? AND ts < ? AND $gc),
                se AS (SELECT session_id, started_at FROM sessions WHERE website_id = ? AND started_at >= ? AND started_at < ? AND pageviews > 0 $sw)
                SELECT b.i, COUNT(se.session_id) AS sessions, SUM(CASE WHEN se.session_id IN (SELECT session_id FROM conv) THEN 1 ELSE 0 END) AS conversions
                FROM b JOIN se ON se.started_at >= b.s AND se.started_at < b.e GROUP BY b.i",
                [...$params, $this->siteId, $minTs, $to + 1800, ...$gp, $this->siteId, $minTs, $to, ...$sp]) as $r) {
                $map[(int)$r['i']] = ['c' => (int)$r['conversions'], 's' => (int)$r['sessions']];
            }
        }
        if ($plan) {
            $starts = $this->dayStarts($plan['a'], $plan['b']);
            $conv = [];
            foreach ($this->all('SELECT day, conversions FROM agg_goals WHERE website_id = ? AND goal_id = ? AND day >= ? AND day <= ?', [$this->siteId, $goal['id'], $plan['a'], $plan['b']]) as $r) $conv[$r['day']] = (int)$r['conversions'];
            foreach ($this->all('SELECT day, sessions FROM agg_totals WHERE website_id = ? AND day >= ? AND day <= ?', [$this->siteId, $plan['a'], $plan['b']]) as $r) {
                $ts = $starts[$r['day']] ?? null;
                if ($ts === null) continue;
                foreach ($buckets as $i => [, $a, $b]) {
                    if ($ts >= $a && $ts < $b) {
                        $map[$i]['c'] = ($map[$i]['c'] ?? 0) + ($conv[$r['day']] ?? 0);
                        $map[$i]['s'] = ($map[$i]['s'] ?? 0) + (int)$r['sessions'];
                        break;
                    }
                }
            }
        }
        $out = [];
        foreach ($buckets as $i => [$label]) $out[] = ['label' => $label, 'visitors' => $map[$i]['c'] ?? 0, 'pageviews' => $map[$i]['s'] ?? 0];
        return $out;
    }

    // ------------------------------------------------------------ real-time (unfiltered)

    public function liveVisitors(?int $now = null): int
    {
        $now ??= time();
        $r = $this->one("SELECT COUNT(DISTINCT visitor_id) AS n FROM events WHERE website_id = ? AND ts >= ? AND visitor_id <> 'server'",
            [$this->siteId, $now - self::ACTIVE_WINDOW]);
        $s = $this->one('SELECT COUNT(*) AS n FROM sessions WHERE website_id = ? AND last_activity >= ? AND visitor_id NOT IN
            (SELECT visitor_id FROM events WHERE website_id = ? AND ts >= ?)',
            [$this->siteId, $now - self::ACTIVE_WINDOW, $this->siteId, $now - self::ACTIVE_WINDOW]);
        return (int)($r['n'] ?? 0) + (int)($s['n'] ?? 0);
    }

    public function realtime(?int $now = null): array
    {
        $now ??= time();
        $since = $now - self::ACTIVE_WINDOW;
        $p = [$this->siteId, $since];
        return [
            'now'       => $now,
            'active'    => $this->liveVisitors($now),
            'pageviews_30m' => (int)($this->one("SELECT COUNT(*) AS n FROM events WHERE website_id = ? AND name = 'pageview' AND ts >= ?",
                                [$this->siteId, $now - 1800])['n'] ?? 0),
            'pages'     => $this->all("SELECT path AS label, COUNT(DISTINCT visitor_id) AS visitors FROM events
                            WHERE website_id = ? AND name = 'pageview' AND ts >= ? GROUP BY path ORDER BY visitors DESC LIMIT 10", $p),
            'countries' => $this->all("SELECT COALESCE(country, '??') AS label, COUNT(DISTINCT visitor_id) AS visitors FROM events
                            WHERE website_id = ? AND ts >= ? AND visitor_id <> 'server' GROUP BY label ORDER BY visitors DESC LIMIT 10", $p),
            'sources'   => $this->all("SELECT COALESCE(source, 'Direct / none') AS label, COUNT(*) AS visitors FROM sessions
                            WHERE website_id = ? AND last_activity >= ? GROUP BY label ORDER BY visitors DESC LIMIT 10", $p),
            'recent'    => $this->all("SELECT name, ts, path, country, city, device, browser, source, props FROM events
                            WHERE website_id = ? AND ts >= ? ORDER BY ts DESC, id DESC LIMIT 40", [$this->siteId, $now - 1800]),
            'per_minute'=> $this->all("SELECT (? - ts) / 60 AS m, COUNT(*) AS n FROM events
                            WHERE website_id = ? AND name = 'pageview' AND ts >= ? GROUP BY m", [$now, $this->siteId, $now - 1800]),
        ];
    }
}
