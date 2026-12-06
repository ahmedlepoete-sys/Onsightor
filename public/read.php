<?php
/**
 * Read-only summary of one website, for the WordPress plugin's dashboard.
 *   GET /read.php?site=SITE_ID&range=today|7d|30d|12m
 *   Authorization: Bearer rk_...   (a read-only key made on the website's page)
 * Totals, a chart, top pages, sources, countries, clicks, downloads and devices. Never visit-level data.
 */
declare(strict_types=1);
require __DIR__ . '/_boot.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

function out(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') out(405, ['error' => 'GET required']);
if (!is_installed()) out(503, ['error' => 'not installed']);
$site = Sites::bySiteId((string)($_GET['site'] ?? ''));
$key = '';
if (preg_match('~^Bearer\s+(\S+)$~i', $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''), $m)) $key = $m[1];
$key = $key ?: (string)($_SERVER['HTTP_X_READ_KEY'] ?? '');
if (!$site || $key === '' || !ReadKeys::check((int)$site['id'], $key)) { usleep(200000); out(401, ['error' => 'invalid site or read key']); }
if (!Db::rateLimit('read:' . $site['id'], 120, 60)) out(429, ['error' => 'rate limit: 120 requests per minute']);

$rk = in_array($_GET['range'] ?? '', ['today', '7d', '30d', '12m'], true) ? $_GET['range'] : '7d';
try {
    if (!is_demo()) (new Aggregator())->catchUp((int)$site['id'], 1.0);
    $range = Range::fromRequest($rk, null, null, $site['timezone'] ?: 'UTC');
    $st = new Stats((int)$site['id']);
    [$pf, $pt] = $range->previous();
    $pick = fn(array $rows, array $keys) => array_map(fn($r) => array_intersect_key($r, array_flip($keys)), $rows);
    // Icons travel inside the answer (small cached favicons as data: URLs), so WordPress needs no login to show them.
    // Only icons already cached by the dashboard are sent; opening your dashboard's reports fetches missing ones.
    $icon = function (?array $f): ?string {
        if (!$f || !is_file($f[0]) || filesize($f[0]) > 24000) return null;
        $mime = Favicons::mime($f[1]);
        if (!preg_match('~^image/(png|x-icon|vnd\.microsoft\.icon|jpeg|gif|webp|svg\+xml)$~', $mime)) return null;
        return 'data:' . $mime . ';base64,' . base64_encode((string)file_get_contents($f[0]));
    };
    $withIcons = function (array $rows, string $kind) use ($icon): array {
        foreach ($rows as &$r) {
            $r['icon'] = null;
            try {
                if ($kind === 'source') { $d = Favicons::domainFor($r['label'] ?? null); if ($d) $r['icon'] = $icon(Favicons::cachedRef($d)); }
                elseif ($k = Favicons::productKey($r['label'] ?? null)) $r['icon'] = $icon(Favicons::cachedRef($k));
            } catch (Throwable $e) { /* no icon */ }
        }
        return $rows;
    };
    out(200, [
        'site' => ['name' => $site['name'], 'domain' => $site['domain']],
        'range' => ['key' => $rk, 'label' => $range->label, 'timezone' => $site['timezone'] ?: 'UTC'],
        'kpis' => $st->kpis($range->from, $range->to),
        'previous' => $st->kpis($pf, $pt),
        'series' => array_map(fn($r, $b) => ['label' => $r['label'], 'ts' => $b[1], 'visitors' => $r['visitors'], 'pageviews' => $r['pageviews']], $st->timeseries($buckets = $range->buckets()), $buckets),
        'hourly' => $rk === 'today',
        'monthly' => $rk === '12m',
        'format' => 3,
        'pages' => $pick($st->topPages($range->from, $range->to, 10), ['label', 'pageviews', 'visitors']),
        'sources' => $withIcons($pick($st->sources($range->from, $range->to, 10), ['label', 'visitors', 'sessions']), 'source'),
        'channels' => $pick($st->report('channels', $range->from, $range->to, 10), ['label', 'visitors']),
        'countries' => $pick($st->countries($range->from, $range->to, 250), ['label', 'visitors']),
        'clicks' => $pick($st->report('outbound', $range->from, $range->to, 10), ['label', 'events', 'visitors']),
        'downloads' => $pick($st->report('downloads', $range->from, $range->to, 10), ['label', 'events', 'visitors']),
        'devices' => $pick($st->report('devices', $range->from, $range->to, 5), ['label', 'visitors']),
        'browsers' => $withIcons($pick($st->report('browsers', $range->from, $range->to, 8), ['label', 'visitors']), 'ua'),
        'os' => $withIcons($pick($st->report('os', $range->from, $range->to, 8), ['label', 'visitors']), 'ua'),
        'live' => $st->liveVisitors(),
        'dashboard' => rtrim((string)config('app_url', ''), '/') . '/index.php?p=overview&site=' . (int)$site['id'],
    ]);
} catch (Throwable $e) {
    app_log('read: ' . $e->getMessage());
    out(500, ['error' => 'internal error']);
}
