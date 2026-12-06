<?php
declare(strict_types=1);

/**
 * Builds small daily summary tables so long periods (months, a year) load fast.
 *  - One row per website and day in agg_totals, per report row in agg_dims, per goal in agg_goals/agg_goal_dims.
 *  - Only completed days are summarised (a day is built 1 hour after it ends, in the website's timezone).
 *    Today — and anything with filters — is always calculated live from the raw data.
 *  - Built newest-first, so recent periods are fast immediately; older days follow (cron, or a little on each dashboard visit).
 *  - Summaries are kept when raw data is deleted by the retention setting, so totals for old periods stay available.
 *  - Changing a website's timezone rebuilds its summaries; a new goal is back-filled for past days.
 */
final class Aggregator
{
    private PDO $db;

    public function __construct(?PDO $db = null) { $this->db = $db ?? Db::get(); }

    private function site(int $id): array
    {
        $st = $this->db->prepare('SELECT * FROM websites WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: throw new RuntimeException('Unknown website');
    }

    /** Latest day that may be summarised (yesterday, once its day ended more than an hour ago). */
    public static function lastBuildableDay(DateTimeZone $tz, int $now): string
    {
        $today = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0);
        $day = $today->modify('-1 day');
        if ($now < $today->getTimestamp() + 3600) $day = $day->modify('-1 day');
        return $day->format('Y-m-d');
    }

    /** Remove every summary of a website (timezone change, website deleted). */
    public function purge(int $siteId): void
    {
        foreach (['agg_totals', 'agg_dims', 'agg_goals', 'agg_goal_dims'] as $t) $this->db->prepare("DELETE FROM $t WHERE website_id = ?")->execute([$siteId]);
        $this->db->prepare('UPDATE websites SET agg_from = NULL, agg_to = NULL, agg_tz = NULL WHERE id = ?')->execute([$siteId]);
        $this->db->prepare('UPDATE goals SET agg_ok = 0 WHERE website_id = ?')->execute([$siteId]);
    }

    public function dropGoal(int $siteId, int $goalId): void
    {
        $this->db->prepare('DELETE FROM agg_goals WHERE website_id = ? AND goal_id = ?')->execute([$siteId, $goalId]);
        $this->db->prepare('DELETE FROM agg_goal_dims WHERE website_id = ? AND goal_id = ?')->execute([$siteId, $goalId]);
    }

    /** [from, to) timestamps of a local day. */
    private function bounds(string $day, DateTimeZone $tz): array
    {
        $a = new DateTimeImmutable($day . ' 00:00:00', $tz);
        return [$a->getTimestamp(), $a->modify('+1 day')->getTimestamp()];
    }

    /** Build (or rebuild) one day for one website. */
    public function buildDay(array $site, string $day): void
    {
        $tz = new DateTimeZone($site['timezone']);
        [$a, $b] = $this->bounds($day, $tz);
        $id = (int)$site['id'];
        $db = $this->db;
        $db->exec('BEGIN IMMEDIATE');
        try {
            foreach (['agg_totals', 'agg_dims', 'agg_goals', 'agg_goal_dims'] as $t) $db->prepare("DELETE FROM $t WHERE website_id = ? AND day = ?")->execute([$id, $day]);
            $db->prepare("INSERT INTO agg_totals(website_id, day, visitors, pageviews, sessions, bounces, pv_sum, duration_sum, s25, s50, s75, s100)
                SELECT ?, ?, e.visitors, e.pageviews, s.sessions, s.bounces, s.pv_sum, s.duration_sum, e.s25, e.s50, e.s75, e.s100 FROM
                (SELECT COUNT(DISTINCT CASE WHEN visitor_id <> 'server' THEN visitor_id END) visitors, COALESCE(SUM(name = 'pageview'), 0) pageviews,
                        COALESCE(SUM(name = 'pageview' AND scroll >= 25), 0) s25, COALESCE(SUM(name = 'pageview' AND scroll >= 50), 0) s50,
                        COALESCE(SUM(name = 'pageview' AND scroll >= 75), 0) s75, COALESCE(SUM(name = 'pageview' AND scroll >= 100), 0) s100
                   FROM events WHERE website_id = ? AND ts >= ? AND ts < ?) e,
                (SELECT COUNT(*) sessions, COALESCE(SUM(CASE WHEN pageviews = 1 AND events = 0 THEN 1 ELSE 0 END), 0) bounces,
                        COALESCE(SUM(pageviews), 0) pv_sum, COALESCE(SUM(duration), 0) duration_sum
                   FROM sessions WHERE website_id = ? AND started_at >= ? AND started_at < ? AND pageviews > 0) s")
                ->execute([$id, $day, $id, $a, $b, $id, $a, $b]);

            $raw = new Stats($id, $db);   // no filters → plain grouped SQL
            foreach (Stats::DIMS as $dim => $def) {
                $cols = Stats::SUM_COLS[$def[0]];
                [$sql, $params] = $raw->rawGroupedSql($dim, $a, $b);
                $db->prepare('INSERT INTO agg_dims(website_id, day, dim, label, ' . implode(', ', $cols) . ') SELECT ?, ?, ?, label, ' . implode(', ', $cols) . " FROM ($sql)")
                    ->execute([$id, $day, $dim, ...$params]);
            }
            $goals = $db->prepare('SELECT * FROM goals WHERE website_id = ?');
            $goals->execute([$id]);
            foreach ($goals->fetchAll() as $g) $this->buildGoalDay($id, $g, $day, $a, $b);
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function buildGoalDay(int $id, array $g, string $day, int $a, int $b): void
    {
        [$gc, $gp] = Goals::condition($g);
        $this->db->prepare("INSERT INTO agg_goals(website_id, day, goal_id, completions, conversions, visitors)
            SELECT ?, ?, ?, COUNT(*), COUNT(DISTINCT session_id), COUNT(DISTINCT visitor_id) FROM events WHERE website_id = ? AND ts >= ? AND ts < ? AND $gc")
            ->execute([$id, $day, $g['id'], $id, $a, $b, ...$gp]);
        foreach (Stats::GOAL_DIMS as $dim) {
            [, $col, , $extra] = Stats::DIMS[$dim] + [3 => null];
            $extra = $extra ? " AND $extra" : '';
            $this->db->prepare("INSERT INTO agg_goal_dims(website_id, day, goal_id, dim, label, conversions)
                SELECT ?, ?, ?, ?, $col, COUNT(*) FROM sessions WHERE website_id = ? AND started_at >= ? AND started_at < ? AND pageviews > 0 $extra
                  AND session_id IN (SELECT session_id FROM events WHERE website_id = ? AND ts >= ? AND ts < ? AND $gc) GROUP BY 5")
                ->execute([$id, $day, $g['id'], $dim, $id, $a, $b, $id, $a, $b + 1800, ...$gp]);
        }
    }

    /**
     * Bring one website's summaries up to date, within a time budget. Returns days built.
     * Order: invalidate if timezone changed → new days → goal back-fills → older history.
     */
    public function catchUp(int $siteId, float $seconds = 1.0, ?int $now = null): int
    {
        $deadline = microtime(true) + $seconds;
        $now ??= time();
        $site = $this->site($siteId);
        if (!empty($site['agg_tz']) && $site['agg_tz'] !== $site['timezone']) { $this->purge($siteId); $site = $this->site($siteId); }
        $tz = new DateTimeZone($site['timezone']);
        $last = self::lastBuildableDay($tz, $now);
        $st = $this->db->prepare('SELECT MIN(ts) FROM events WHERE website_id = ?');
        $st->execute([$siteId]);
        $minTs = $st->fetchColumn();
        if (!$minTs) return 0;                                                   // no data yet
        $first = (new DateTimeImmutable('@' . (int)$minTs))->setTimezone($tz)->format('Y-m-d');
        if ($first > $last) return 0;
        $built = 0;
        $set = function (?string $from, ?string $to) use ($siteId, $site) {
            $this->db->prepare('UPDATE websites SET agg_from = ?, agg_to = ?, agg_tz = ? WHERE id = ?')->execute([$from, $to, $site['timezone'], $siteId]);
        };
        $from = $site['agg_from']; $to = $site['agg_to'];
        // 1. new days after agg_to (or start at the latest day)
        $d = $to ? (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d') : $last;
        while ($d <= $last && microtime(true) < $deadline) {
            $this->buildDay($site, $d);
            $built++;
            $to = $d; $from ??= $d;
            $set($from, $to);
            $d = (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d');
        }
        // 2. goals created since the days were built
        $goals = $this->db->prepare('SELECT * FROM goals WHERE website_id = ? AND agg_ok = 0');
        $goals->execute([$siteId]);
        foreach ($goals->fetchAll() as $g) {
            if (!$from || microtime(true) >= $deadline) break;
            $this->db->exec('BEGIN IMMEDIATE');
            try {
                $this->dropGoal($siteId, (int)$g['id']);
                for ($x = new DateTimeImmutable($from); $x->format('Y-m-d') <= $to; $x = $x->modify('+1 day')) {
                    [$a, $b] = $this->bounds($x->format('Y-m-d'), $tz);
                    $this->buildGoalDay($siteId, $g, $x->format('Y-m-d'), $a, $b);
                }
                $this->db->prepare('UPDATE goals SET agg_ok = 1 WHERE id = ?')->execute([$g['id']]);
                $this->db->exec('COMMIT');
            } catch (Throwable $e) { $this->db->exec('ROLLBACK'); throw $e; }
        }
        // 3. older history, newest first
        if ($from) {
            $d = (new DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
            while ($d >= $first && microtime(true) < $deadline) {
                $this->buildDay($site, $d);
                $built++;
                $from = $d;
                $set($from, $to);
                $d = (new DateTimeImmutable($d))->modify('-1 day')->format('Y-m-d');
            }
        }
        return $built;
    }

    /** All websites (cron). */
    public function catchUpAll(float $seconds = 240.0): array
    {
        $log = [];
        $sites = $this->db->query('SELECT id, domain FROM websites')->fetchAll();
        $per = max(5.0, $seconds / max(1, count($sites)));
        foreach ($sites as $s) {
            try { $n = $this->catchUp((int)$s['id'], $per); if ($n) $log[] = "summaries {$s['domain']}: $n day(s)"; }
            catch (Throwable $e) { $log[] = "summaries {$s['domain']} failed: " . $e->getMessage(); app_log('Aggregator: ' . $e->getMessage()); }
        }
        return $log;
    }
}
