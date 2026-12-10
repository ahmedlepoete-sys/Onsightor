<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';

if (!is_installed()) { header('Location: install.php'); exit; }

Security::sendPageHeaders();
date_default_timezone_set((string)config('timezone', 'UTC'));

$p = (string)($_GET['p'] ?? '');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

// ---------------------------------------------------------------- public demo
// Anyone can look, nobody can change anything: every change is refused here, before any code that
// could save it, and the database itself is opened read-only (Db::get). No sign-in, no session.
if (is_demo()) {
    $_SESSION = [];
    if (!demo_indexable()) header('X-Robots-Tag: noindex, nofollow');
    if ($isPost || !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        http_response_code(403);
        View::render('demo_blocked', ['bare' => true, 'title' => 'Demo']);
        exit;
    }
    if (!in_array($p, ['', 'overview', 'report', 'visits', 'visitor', 'sites', 'realtime', 'realtime_json', 'favicon', 'ricon', 'uaicon'], true)) {
        header('Location: index.php');
        exit;
    }
} else {
    Auth::start();
}

if ($isPost && !Auth::verifyCsrf()) {
    http_response_code(400);
    exit('Your session expired. Go back, reload the page and try again.');
}
// Search Console and recordings are premium: the free edition refuses their actions.
if ($isPost && !has_premium() && in_array($_POST['action'] ?? '', ['gsc_property', 'gsc_key', 'gsc_remove', 'gsc_sync', 'rec_retention', 'rec_site', 'rec_delete'], true)) {
    header('Location: index.php?p=settings', true, 303);
    exit;
}

// ---------------------------------------------------------------- public routes
if ($p === 'login') {
    if (Auth::check()) { header('Location: index.php'); exit; }
    $error = null;
    if ($isPost && isset($_POST['code'])) {
        $error = Auth::verify2fa((string)$_POST['code']);
        if ($error === null) { header('Location: index.php'); exit; }
    } elseif ($isPost) {
        $error = Auth::attempt(trim((string)($_POST['username'] ?? '')), (string)($_POST['password'] ?? ''));
        if ($error === null) { header('Location: index.php'); exit; }
        if ($error === '2fa') $error = null;
    }
    if (isset($_GET['restart'])) unset($_SESSION['pending']);
    if ($error === null && ($wait = Auth::lockedFor())) $error = Auth::lockMessage($wait);
    View::render('login', ['error' => $error, 'bare' => true, 'title' => 'Sign in', 'step2' => Auth::pending2fa()]);
    exit;
}

if (!is_demo() && !Auth::check()) {
    if ($p === 'realtime_json') { http_response_code(401); exit; }
    header('Location: index.php?p=login');
    exit;
}

if ($p === 'logout' && $isPost) {
    Auth::logout();
    header('Location: index.php?p=login');
    exit;
}

// Lazy daily maintenance when cron is not configured (no backup here to keep page loads fast).
if (!is_demo() && !$isPost && in_array($p, ['', 'overview', 'sites'], true) && Maintenance::dueLazy()) {
    try { Maintenance::run((bool)Db::setting('lazy_backup', '1')); } catch (Throwable $e) { app_log('maintenance: ' . $e->getMessage()); }
}

$sites = Sites::all();
if ($p === '') $p = count($sites) > 1 && !isset($_GET['site']) ? 'sites' : 'overview';
$site = null;
if (isset($_GET['site'])) $site = Sites::byId((int)$_GET['site']);
if (!$site && isset($_SESSION['site'])) $site = Sites::byId((int)$_SESSION['site']);
if (!$site && $sites) $site = $sites[0];
if ($site && !is_demo()) $_SESSION['site'] = (int)$site['id'];

$reports = [
    'pages'     => ['Pages', ['pages' => 'Top pages', 'entry' => 'Landing pages', 'exit' => 'Exit pages', 'titles' => 'Page titles', 'hostnames' => 'Hostnames']],
    'sources'   => ['Traffic sources', ['channels' => 'Channels', 'sources' => 'Sources', 'referrers' => 'Referring sites', 'ai' => 'AI assistants', 'search' => 'Search engines', 'social' => 'Social networks']],
    'campaigns' => ['Campaigns', ['campaigns' => 'Campaigns']],
    'locations' => ['Locations', ['countries' => 'Countries', 'cities' => 'Cities']],
    'devices'   => ['Devices', ['devices' => 'Device types', 'browsers' => 'Browsers', 'os' => 'Operating systems', 'screens' => 'Screen sizes']],
    'events'    => ['Events', ['events' => 'Custom events', 'outbound' => 'Outbound links', 'downloads' => 'File downloads', 'notfound' => '404 pages']],
    'goals'     => ['Goals', ['goals' => 'Goals']],
    'search'    => ['Search keywords', ['queries' => 'Keywords', 'gscpages' => 'Pages', 'gsccountries' => 'Countries', 'gscdevices' => 'Devices', 'opportunities' => 'Opportunities']],
];
if (!has_premium()) unset($reports['search']);   // Search Console keywords are premium
define('REPORTS', $reports);

$redirect = function (string $to): never { header('Location: ' . $to); exit; };
// Keep daily summaries current: a short time slice per page load (cron does the heavy lifting).
$catchUp = function (int $siteId, float $sec) { if (is_demo()) return; try { (new Aggregator())->catchUp($siteId, $sec); } catch (Throwable $e) { app_log('Aggregator: ' . $e->getMessage()); } };
if (!$isPost && $site && in_array($p, ['overview', 'report', 'visits'], true)) $catchUp((int)$site['id'], 1.0);
if (!is_demo() && !$isPost && in_array($p, ['', 'overview', 'sites', 'websites'], true)) { try { GeoUpdate::lazy(); } catch (Throwable $e) { app_log('GeoIP: ' . $e->getMessage()); } }
if (!is_demo() && !$isPost && in_array($p, ['', 'overview', 'sites', 'websites'], true)) { try { Ping::lazy(); } catch (Throwable $e) { app_log('install report: ' . $e->getMessage()); } }
if (!is_demo() && !$isPost && in_array($p, ['', 'overview', 'sites', 'websites'], true)) { try { CloudBackup::lazy(); } catch (Throwable $e) { app_log('cloud backup: ' . $e->getMessage()); } }
if (!is_demo() && !$isPost && in_array($p, ['', 'overview', 'sites', 'websites'], true)) { try { Favicons::lazy(); } catch (Throwable $e) { app_log('favicon: ' . $e->getMessage()); } }
$realtime = function (int $siteId): array {
    $rt = (new Stats($siteId))->realtime();
    foreach ($rt['countries'] as &$c) { $c['name'] = View::country($c['label']); $c['flag'] = View::flagCode($c['label']); }
    unset($c);
    foreach ($rt['sources'] as &$c) { $c['icon'] = View::sourceIconUrl($c['label']); }
    unset($c);
    foreach ($rt['recent'] as &$r) {
        $r['icon'] = View::sourceIconUrl($r['source']);
        $r['bicon'] = View::uaIconUrl($r['browser']);
        $r['flag'] = View::flagCode($r['country']);
        $r['ago'] = View::ago((int)$r['ts']);
        unset($r['props']);
    }
    unset($r);
    return $rt;
};

switch ($p) {
    case 'overview':
    case 'report':
        if (!$site) $redirect(View::url(['p' => 'websites']));
        $range = Range::fromRequest((string)($_GET['range'] ?? '7d'), $_GET['from'] ?? null, $_GET['to'] ?? null, $site['timezone']);
        $filters = Stats::cleanFilters($_GET['f'] ?? []);
        $st = new Stats((int)$site['id'], null, $filters);
        [$pf, $pt] = $range->previous();
        $vars = [
            'site' => $site, 'sites' => $sites, 'range' => $range, 'filters' => $filters, 'st' => $st,
            'kpi' => $st->kpis($range->from, $range->to), 'prev' => $st->kpis($pf, $pt), 'live' => $st->liveVisitors(),
            'series' => $st->timeseries($range->buckets()),
        ];
        View::$ctx = ['p' => $p, 'site' => (int)$site['id']] + $range->query() + ['f' => $filters];
        $tzSite = new DateTimeZone($site['timezone']);
        $dayA = (new DateTimeImmutable('@' . $range->from))->setTimezone($tzSite)->format('Y-m-d');
        $dayB = (new DateTimeImmutable('@' . ($range->to - 1)))->setTimezone($tzSite)->format('Y-m-d');
        $vars['noteList'] = Annotations::between((int)$site['id'], $dayA, $dayB);
        $vars['chartNotes'] = Annotations::forBuckets($vars['noteList'], $range->buckets(), $tzSite);
        if ($p === 'overview') {
            View::render('overview', $vars + ['title' => $site['name'], 'page' => 'overview', 'heading' => 'Overview']);
            break;
        }
        $r = (string)($_GET['r'] ?? 'pages');
        if (!isset(REPORTS[$r])) $r = 'pages';
        $tab = (string)($_GET['tab'] ?? '');
        if (!isset(REPORTS[$r][1][$tab])) $tab = array_key_first(REPORTS[$r][1]);
        $search = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
        View::$ctx += ['r' => $r, 'tab' => $tab, 'q' => $search];
        foreach (['sort' => '~^[a-z_]{1,20}$~', 'dir' => '~^(asc|desc)$~', 'pg' => '~^\d{1,6}$~', 'n' => '~^\d{1,3}$~'] as $k => $re) {
            if (isset($_GET[$k]) && is_string($_GET[$k]) && preg_match($re, $_GET[$k])) View::$ctx[$k] = $_GET[$k];
        }
        if ($r === 'goals') {
            if ($isPost) {
                $action = (string)($_POST['action'] ?? '');
                if ($action === 'goal_add') {
                    $err = Goals::create((int)$site['id'], (string)($_POST['name'] ?? ''), (string)($_POST['type'] ?? ''), (string)($_POST['match'] ?? ''),
                        (string)($_POST['prop_key'] ?? ''), (string)($_POST['prop_value'] ?? ''));
                    View::flash($err ?? 'Goal created.', $err ? 'err' : 'ok');
                    if (!$err) $redirect(View::here(['goal' => (int)Db::get()->lastInsertId()]));
                } elseif ($action === 'goal_delete') {
                    Goals::delete((int)($_POST['id'] ?? 0), (int)$site['id']);
                    View::flash('Goal deleted.');
                    $redirect(View::here(['goal' => null]));
                }
                $redirect(View::here());
            }
            $goals = Goals::all((int)$site['id']);
            $goal = isset($_GET['goal']) ? Goals::get((int)$_GET['goal'], (int)$site['id']) : ($goals[0] ?? null);
            if ($goal) View::$ctx['goal'] = (int)$goal['id'];
            $summaries = [];
            foreach ($goals as $g) $summaries[$g['id']] = [$st->goalSummary($g, $range->from, $range->to), $st->goalSummary($g, $pf, $pt)];
            $evNames = array_column(Db::get()->query("SELECT DISTINCT name FROM events WHERE website_id = " . (int)$site['id'] . " AND name <> 'pageview' AND ts > " . (time() - 90 * 86400) . " LIMIT 100")->fetchAll(), 'name');
            $pagePaths = array_column($st->report('pages', time() - 30 * 86400, time() + 1, 100), 'label');
            View::render('goals', $vars + ['title' => 'Goals · ' . $site['name'], 'page' => 'report:goals', 'heading' => 'Goals',
                'goals' => $goals, 'goal' => $goal, 'summaries' => $summaries, 'evNames' => $evNames, 'pagePaths' => $pagePaths,
                'gseries' => $goal ? $st->goalSeries($goal, $range->buckets()) : [], 'r' => $r, 'tab' => $tab]);
            break;
        }
        if ($r === 'search') {
            // Incremental refresh when stale (the first, long back-fill runs from cron or the Sync button)
            if (has_premium() && Gsc::dueLazy($site) && !empty($site['gsc_synced_until'])) {
                @set_time_limit(120);
                try { Gsc::syncSite($site); } catch (Throwable $e) { /* error shown from websites.gsc_error */ }
                $site = Sites::byId((int)$site['id']);
            }
            $ss = new SearchStats((int)$site['id'], new DateTimeZone($site['timezone']), $filters);
            $sseries = $ss->timeseries($range->from, $range->to);
            $sNotes = [];
            foreach ($vars['noteList'] as $n) {
                $i = (int)((strtotime($n['day'] . ' UTC') - strtotime($dayA . ' UTC')) / 86400);
                if (isset($sseries[$i])) $sNotes[$i] = ['i' => $i, 'text' => (isset($sNotes[$i]) ? $sNotes[$i]['text'] . ' · ' : '') . ($n['website_id'] === null ? '★ ' : '') . $n['text']];
            }
            View::render('search', ['noteList' => $vars['noteList'], 'chartNotes' => array_values($sNotes), 'site' => $site, 'sites' => $sites, 'range' => $range, 'filters' => $filters, 'ss' => $ss,
                'skpi' => $ss->kpis($range->from, $range->to), 'sprev' => $ss->kpis($pf, $pt), 'sseries' => $sseries,
                'live' => $vars['live'], 'title' => 'Search keywords · ' . $site['name'], 'page' => 'report:search', 'heading' => 'Search keywords',
                'r' => $r, 'tab' => $tab, 'report' => REPORTS[$r], 'search' => $search]);
            break;
        }
        View::render('report', $vars + ['title' => REPORTS[$r][0] . ' · ' . $site['name'], 'page' => 'report:' . $r,
            'heading' => REPORTS[$r][0], 'r' => $r, 'tab' => $tab, 'report' => REPORTS[$r], 'search' => $search]);
        break;

    case 'visits':
    case 'visitor':
        if (!$site) $redirect(View::url(['p' => 'websites']));
        $filters = Stats::cleanFilters($_GET['f'] ?? []);
        $st = new Stats((int)$site['id'], null, $filters);
        $goalsAll = Goals::all((int)$site['id']);
        if ($p === 'visitor') {
            $vid = (string)($_GET['vid'] ?? '');
            $sessions = preg_match('~^[a-f0-9]{24}$~', $vid) ? $st->visitorSessions($vid) : [];
            if (!$sessions) { View::flash('This visitor is no longer available.', 'warn'); $redirect(View::url(['p' => 'visits'])); }
            View::render('visitor', ['title' => 'Visitor profile', 'site' => $site, 'sites' => $sites, 'page' => 'visits',
                'sessions' => $sessions, 'events' => $st->sessionEvents(array_column($sessions, 'session_id')), 'goalsAll' => $goalsAll]);
            break;
        }
        $range = Range::fromRequest((string)($_GET['range'] ?? 'today'), $_GET['from'] ?? null, $_GET['to'] ?? null, $site['timezone']);
        View::$ctx = ['p' => 'visits', 'site' => (int)$site['id']] + $range->query() + ['f' => $filters];
        $perPage = (int)($_GET['n'] ?? 50);
        if (!in_array($perPage, [25, 50, 100, 250, 500], true)) $perPage = 50;
        $total = $st->visitsCount($range->from, $range->to);
        $pageNo = max(1, min((int)($_GET['pg'] ?? 1), max(1, (int)ceil($total / $perPage))));
        if ($perPage !== 50) View::$ctx['n'] = (string)$perPage;
        if ($pageNo > 1) View::$ctx['pg'] = (string)$pageNo;
        $visits = $st->visits($range->from, $range->to, $perPage, ($pageNo - 1) * $perPage);
        View::render('visits', ['title' => 'Visits log · ' . $site['name'], 'site' => $site, 'sites' => $sites, 'page' => 'visits',
            'heading' => 'Visits log', 'range' => $range, 'filters' => $filters, 'live' => $st->liveVisitors(),
            'visits' => $visits, 'events' => $st->sessionEvents(array_column($visits, 'session_id')), 'total' => $total,
            'perPage' => $perPage, 'pageNo' => $pageNo, 'goalsAll' => $goalsAll, 'vcounts' => $st->visitCounts(array_column($visits, 'visitor_id')),
            'past' => $st->pastVisits($visits)]);
        break;

    case 'sites':
        foreach ($sites as $s0) $catchUp((int)$s0['id'], 0.4);
        $rows = []; $tot = ['live' => 0, 'today' => 0, 'v30' => 0, 'p30' => 0, 'pv30' => 0, 'ppv30' => 0];
        foreach ($sites as $s) {
            $st = new Stats((int)$s['id']);
            $r30 = Range::fromRequest('30d', null, null, $s['timezone']);
            [$pf, $pt] = $r30->previous();
            $k30 = $st->kpis($r30->from, $r30->to); $p30 = $st->kpis($pf, $pt);
            $rt = Range::fromRequest('today', null, null, $s['timezone']);
            $r7 = Range::fromRequest('7d', null, null, $s['timezone']);
            $goalsS = Goals::all((int)$s['id']);
            $conv = null;
            if ($goalsS) {   // visits that completed at least one goal
                $conds = []; $gp = [];
                foreach ($goalsS as $g) { [$c, $pp] = Goals::condition($g); $conds[] = "($c)"; array_push($gp, ...$pp); }
                $q = Db::get()->prepare('SELECT COUNT(DISTINCT session_id) FROM events WHERE website_id = ? AND ts >= ? AND ts < ? AND (' . implode(' OR ', $conds) . ')');
                $q->execute([$s['id'], $r30->from, $r30->to, ...$gp]);
                $conv = (int)$q->fetchColumn();
            }
            $gsc = null;
            if (!empty($s['gsc_property'])) $gsc = (new SearchStats((int)$s['id'], new DateTimeZone($s['timezone'])))->kpis($r30->from, $r30->to)['clicks'];
            $src = $st->report('sources', $r30->from, $r30->to, 1);
            $row = ['site' => $s, 'live' => $st->liveVisitors(), 'today' => $st->kpis($rt->from, $rt->to)['visitors'],
                'v7' => $st->kpis($r7->from, $r7->to)['visitors'], 'v30' => $k30['visitors'], 'p30' => $p30['visitors'],
                'pv30' => $k30['pageviews'], 'spark' => array_column($st->timeseries($r30->buckets()), 'visitors'),
                'source' => $src[0]['label'] ?? null, 'goals' => $conv, 'gsc' => $gsc];
            $rows[] = $row;
            $tot['live'] += $row['live']; $tot['today'] += $row['today']; $tot['v30'] += $row['v30']; $tot['p30'] += $p30['visitors'];
            $tot['pv30'] += $row['pv30']; $tot['ppv30'] += $p30['pageviews'];
        }
        usort($rows, fn($a, $b) => $b['v30'] <=> $a['v30']);
        View::render('sites', ['title' => 'All websites', 'sites' => $sites, 'site' => $site, 'page' => 'sites', 'rows' => $rows, 'tot' => $tot]);
        break;

    case 'note':
        $back = (string)($_POST['back'] ?? 'index.php');
        if (!preg_match('~^index\.php(\?[^\s]*)?$~', $back)) $back = 'index.php';
        if ($isPost) {
            if (($_POST['action'] ?? '') === 'add') {
                $sid = (int)($_POST['site'] ?? 0);
                $err = Sites::byId($sid) ? Annotations::add(!empty($_POST['all']) ? null : $sid, (string)($_POST['day'] ?? ''), (string)($_POST['text'] ?? '')) : 'Unknown website.';
                View::flash($err ?? 'Note added.', $err ? 'err' : 'ok');
            } elseif (($_POST['action'] ?? '') === 'delete') {
                Annotations::delete((int)($_POST['id'] ?? 0));
                View::flash('Note deleted.');
            }
        }
        $redirect($back);

    case 'favicon':
        $fs = Sites::byId((int)($_GET['id'] ?? 0));
        if (!$fs) { http_response_code(404); exit; }
        Favicons::serve($fs);

    case 'ricon':   // icon of a referring site / source (fetched once, cached)
        $d = strtolower(trim((string)($_GET['d'] ?? '')));
        if (!preg_match('~^([a-z0-9-]{1,63}\.)+[a-z][a-z0-9-]{1,62}$~', $d) || strlen($d) > 253) { http_response_code(404); exit; }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // don't block other requests while fetching
        Favicons::serveRef($d);

    case 'uaicon':   // browser / operating-system icon (whitelisted names only)
        $k = Favicons::productKey((string)($_GET['k'] ?? ''));
        if (!$k) { http_response_code(404); exit; }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        Favicons::serveRef($k, true, (string)$_GET['k']);

    case 'recording':   // session replay player
        if (!has_premium()) $redirect(View::url(['p' => 'visits']));
        $rec = Recordings::get((int)($_GET['id'] ?? 0));
        $rs = $rec ? Sites::byId((int)$rec['website_id']) : null;
        if (!$rec || !$rs) { View::flash('That recording no longer exists.', 'warn'); $redirect(View::url(['p' => 'visits'])); }
        if ($isPost && ($_POST['action'] ?? '') === 'delete') {
            if ($rec['session_id']) { foreach (Recordings::forSession($rec['session_id']) as $sr) if ($full = Recordings::get((int)$sr['id'])) Recordings::delete($full); }
            Recordings::delete($rec);
            View::flash('Recording deleted.');
            $redirect(View::url(['p' => 'visits', 'site' => $rs['id']]));
        }
        $sess = null;
        if ($rec['session_id']) { $q = Db::get()->prepare('SELECT * FROM sessions WHERE session_id = ?'); $q->execute([$rec['session_id']]); $sess = $q->fetch() ?: null; }
        // The replay shows your site's own styles, images and fonts, so this page allows loading them (scripts stay blocked).
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https: http:; img-src 'self' data: blob: https: http:; font-src 'self' data: https: http:; media-src 'self' blob: https:; connect-src 'self'; frame-src 'self' about: blob:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'");
        View::render('recording', ['title' => 'Recording · ' . $rs['name'], 'rec' => $rec, 'site' => $rs, 'sites' => $sites, 'page' => 'visits', 'sess' => $sess,
            'siblings' => $rec['session_id'] ? Recordings::forSession($rec['session_id']) : [$rec], 'player' => true]);
        break;

    case 'recording_data':
        if (!has_premium()) $redirect(View::url(['p' => 'visits']));
        $rec = Recordings::get((int)($_GET['id'] ?? 0));
        if (!$rec) { http_response_code(404); exit; }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, max-age=3600');
        [$evs, $cut] = Recordings::squeezeIdle(Recordings::visitEvents($rec));
        header('X-Idle-Removed: ' . $cut);
        echo json_encode($evs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;

    case 'realtime':
        if (!$site) $redirect(View::url(['p' => 'websites']));
        View::render('realtime', ['title' => 'Real-time · ' . $site['name'], 'site' => $site, 'sites' => $sites, 'page' => 'realtime',
            'rt' => $realtime((int)$site['id'])]);
        break;

    case 'realtime_json':
        header('Content-Type: application/json; charset=utf-8');
        echo $site ? json_encode($realtime((int)$site['id']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '{}';
        break;

    case 'websites':
        if ($isPost) {
            $action = (string)($_POST['action'] ?? '');
            $name = trim((string)($_POST['name'] ?? ''));
            $domain = Sites::normalizeDomain((string)($_POST['domain'] ?? ''));
            $tz = (string)($_POST['timezone'] ?? 'UTC');
            $validDomain = (bool)preg_match('~^[a-z0-9-]+(\.[a-z0-9-]+)+$~', $domain) || $domain === 'localhost';
            if ($action === 'create') {
                if (!Sites::canAdd()) {
                    View::flash('The free version tracks up to ' . Sites::FREE_LIMIT . ' websites. Delete one to add another, or upgrade to Premium when it is available.', 'err');
                    $redirect(View::url(['p' => 'websites']));
                }
                if ($name === '' || !$validDomain || !Sites::validTimezone($tz)) {
                    View::flash('Enter a name, a valid domain (example.com) and a timezone.', 'err');
                    $redirect(View::url(['p' => 'websites']));
                }
                [$id, $key] = Sites::create(mb_substr($name, 0, 80), $domain, $tz);
                try { Favicons::refresh(Sites::byId($id)); } catch (Throwable $e) { /* icon is optional */ }
                $_SESSION['new_api_key'] = [$id, $key];
                View::flash('Website added. Install the tracking code below.');
                $redirect(View::url(['p' => 'website', 'id' => $id]));
            }
            $id = (int)($_POST['id'] ?? 0);
            if (!Sites::byId($id)) $redirect(View::url(['p' => 'websites']));
            if ($action === 'update') {
                if ($name === '' || !$validDomain || !Sites::validTimezone($tz)) {
                    View::flash('Enter a name, a valid domain and a timezone.', 'err');
                } else {
                    $keep = implode(',', array_filter(array_map(fn($x) => preg_replace('~[^A-Za-z0-9_\-\[\]]~', '', trim($x)), explode(',', (string)($_POST['keep_params'] ?? '')))));
                    $domainChanged = Sites::byId($id)['domain'] !== $domain;
                    Sites::update($id, mb_substr($name, 0, 80), $domain, $tz, $keep);
                    if ($domainChanged) {   // new domain → new icon
                        Db::get()->prepare('UPDATE websites SET favicon = NULL, favicon_at = NULL WHERE id = ?')->execute([$id]);
                        foreach (glob(Favicons::dir() . '/' . $id . '.*') ?: [] as $old) @unlink($old);
                        try { Favicons::refresh(Sites::byId($id)); } catch (Throwable $e) {}
                    }
                    $ah = trim((string)($_POST['alert_hours'] ?? ''));
                    Db::get()->prepare('UPDATE websites SET alert_hours = ? WHERE id = ?')->execute([$ah === '' ? null : max(0, min(720, (int)$ah)), $id]);
                    View::flash('Website saved.');
                }
                $redirect(View::url(['p' => 'website', 'id' => $id]));
            }
            if ($action === 'favicon') {
                $ok = false;
                try { $ok = Favicons::refresh(Sites::byId($id)); } catch (Throwable $e) {}
                View::flash($ok ? 'Website icon updated.' : 'No icon found on ' . Sites::byId($id)['domain'] . ' (the coloured letter is used instead).', $ok ? 'ok' : 'warn');
                $redirect(View::url(['p' => 'website', 'id' => $id]));
            }
            if ($action === 'gsc_property') {
                $prop = trim((string)($_POST['gsc_property'] ?? ''));
                if ($prop !== '' && !preg_match('~^(sc-domain:[a-z0-9.-]+|https?://[^\s]+/)$~i', $prop)) {
                    View::flash('Use the exact property name from Search Console, e.g. sc-domain:example.com or https://example.com/', 'err');
                } else {
                    Sites::setGscProperty($id, $prop);
                    View::flash($prop ? 'Search Console property saved. Use Settings → Sync now to import keywords.' : 'Search Console disconnected for this website.');
                }
                $redirect(View::url(['p' => 'website', 'id' => $id]));
            }
            if ($action === 'read_key' && !is_demo()) {
                $_SESSION['new_read_key'] = [$id, ReadKeys::create($id)];
                View::flash('Read key made. Any older read key no longer works.');
                $redirect(View::url(['p' => 'website', 'id' => $id]) . '#read-key');
            }
            if ($action === 'read_key_off' && !is_demo()) {
                ReadKeys::revoke($id);
                View::flash('Read key turned off.');
                $redirect(View::url(['p' => 'website', 'id' => $id]) . '#read-key');
            }
            if ($action === 'regen_key') {
                $_SESSION['new_api_key'] = [$id, Sites::regenerateKey($id)];
                View::flash('New API key generated. The old key no longer works.');
                $redirect(View::url(['p' => 'website', 'id' => $id]));
            }
            if ($action === 'delete' && ($_POST['confirm'] ?? '') === 'DELETE') {
                Sites::delete($id);
                unset($_SESSION['site']);
                View::flash('Website and all its data deleted.');
            } elseif ($action === 'delete') {
                View::flash('Type DELETE to confirm.', 'err');
                $redirect(View::url(['p' => 'website', 'id' => $id]));
            }
            $redirect(View::url(['p' => 'websites']));
        }
        $today = [];
        foreach ($sites as $s) {
            $r = Range::fromRequest('today', null, null, $s['timezone']);
            $today[$s['id']] = (new Stats((int)$s['id']))->kpis($r->from, $r->to);
        }
        View::render('websites', ['title' => 'Websites', 'sites' => $sites, 'site' => $site, 'page' => 'websites', 'today' => $today]);
        break;

    case 'relay_file':
        header('Content-Type: application/x-httpd-php');
        header('Content-Disposition: attachment; filename="onsightor.php"');
        header('Cache-Control: no-store');
        echo Relay::file();
        exit;

    case 'website':
        $w = Sites::byId((int)($_GET['id'] ?? 0));
        if (!$w) $redirect(View::url(['p' => 'websites']));
        $newKey = null;
        if (isset($_SESSION['new_api_key']) && $_SESSION['new_api_key'][0] === (int)$w['id']) $newKey = $_SESSION['new_api_key'][1];
        unset($_SESSION['new_api_key']);
        $newReadKey = null;
        if (isset($_SESSION['new_read_key']) && $_SESSION['new_read_key'][0] === (int)$w['id']) $newReadKey = $_SESSION['new_read_key'][1];
        unset($_SESSION['new_read_key']);
        $gscProps = null; $gscErr = null;
        if (Gsc::configured()) { try { $gscProps = Gsc::properties(); } catch (Throwable $e) { $gscErr = $e->getMessage(); } }
        View::render('website', ['title' => $w['name'], 'w' => $w, 'sites' => $sites, 'site' => $site, 'page' => 'websites', 'newKey' => $newKey, 'newReadKey' => $newReadKey,
            'gscProps' => $gscProps, 'gscErr' => $gscErr]);
        break;

    case 'backups':
        $cb = CloudBackup::settings();
        if ($isPost) {
            $action = (string)($_POST['action'] ?? '');
            $to = View::url(['p' => 'backups']);
            try {
                if ($action === 'save') {
                    $cb = CloudBackup::fromForm($_POST);
                    $code = trim((string)($_POST['dropbox']['code'] ?? ''));
                    if ($cb['dest'] === 'dropbox' && !empty($_POST['dbx_remove'])) {
                        $cb['dropbox']['refresh_token'] = '';
                        CloudBackup::save($cb);
                        View::flash('Dropbox disconnected. Backups already there stay in your Dropbox.');
                    } elseif ($cb['dest'] === 'dropbox' && $code !== '') {
                        $cb['dropbox']['refresh_token'] = BackupDropbox::finish(BackupDropbox::appKey($cb['dropbox']), $code);
                        CloudBackup::save($cb);
                        View::flash('Dropbox connected. ' . CloudBackup::destination($cb)->test());
                    } else {
                        CloudBackup::save($cb);
                        if (!empty($_POST['test']) && $cb['dest'] !== '') {
                            if (!CloudBackup::ready($cb)) throw new RuntimeException($cb['dest'] === 'dropbox' ? 'Saved. Now click “Get Dropbox auth code”, then paste the code.' : 'Saved, but some connection details are missing.');
                            $d = CloudBackup::destination($cb);
                            View::flash('Saved. ' . $d->test());
                            CloudBackup::remember($d, $cb);
                        } else {
                            View::flash('Backup settings saved.');
                        }
                    }
                } elseif ($action === 'run') {
                    @set_time_limit(0);
                    View::flash(ucfirst(preg_replace('~^cloud backup: ~', 'Backup done: ', CloudBackup::run(true))));
                } elseif ($action === 'restore' || $action === 'restore_upload') {
                    if (!Auth::confirmPassword((string)($_POST['password'] ?? ''))) throw new RuntimeException('Password incorrect.');
                    @set_time_limit(0);
                    $mode = ($_POST['mode'] ?? '') === 'essential' ? 'essential' : 'all';
                    $tmp = BackupArchive::tmpDir() . '/incoming-' . bin2hex(random_bytes(4)) . '.zip';
                    try {
                        if ($action === 'restore_upload') {
                            $f = $_FILES['backup'] ?? null;
                            if (!$f || ($f['error'] ?? 4) !== UPLOAD_ERR_OK) throw new RuntimeException(in_array((int)($f['error'] ?? 4), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'The file is larger than this server accepts (' . ini_get('upload_max_filesize') . '). Put it in storage/backups over SFTP instead.' : 'Choose a backup .zip file.');
                            if (!move_uploaded_file($f['tmp_name'], $tmp)) throw new RuntimeException('Could not save the upload.');
                        } else {
                            $name = basename((string)($_POST['name'] ?? ''));
                            if (($_POST['where'] ?? '') === 'local') {
                                $src = storage_dir('backups') . '/' . $name;
                                if (!preg_match('~^(onsightor-backup-|before-restore-)[A-Za-z0-9-]+\.zip$~', $name) || !is_file($src)) throw new RuntimeException('That backup is no longer there.');
                                if (!copy($src, $tmp)) throw new RuntimeException('Could not copy the backup.');
                            } else {
                                if (!BackupArchive::isOurs($name)) throw new RuntimeException('Unknown backup.');
                                CloudBackup::destination($cb)->get($name, $tmp);
                            }
                        }
                        $safety = BackupRestore::inPlace($tmp, $mode);
                    } finally {
                        @unlink($tmp);
                    }
                    View::flash(($mode === 'all' ? 'Everything was restored' : 'The database and settings were restored') . '. To undo, restore ' . $safety . ' from the list below.');
                }
            } catch (Throwable $e) {
                View::flash($e->getMessage(), str_starts_with($e->getMessage(), 'Saved') ? 'warn' : 'err');
            }
            $redirect($to);
        }
        $remote = null; $remoteErr = null;
        if (CloudBackup::ready($cb)) {
            try { $remote = CloudBackup::list(); } catch (Throwable $e) { $remoteErr = $e->getMessage(); }
        }
        View::render('backups', ['title' => 'Backups', 'sites' => $sites, 'site' => $site, 'page' => 'backups', 'cb' => $cb, 'status' => CloudBackup::status(), 'remote' => $remote, 'remoteErr' => $remoteErr,
            'local' => BackupRestore::localFiles(),
            'dbxLink' => BackupDropbox::appKey($cb['dropbox']) !== '' && $cb['dropbox']['refresh_token'] === '' ? BackupDropbox::pendingLink(BackupDropbox::appKey($cb['dropbox'])) : null]);
        break;

    case 'settings':
        if ($isPost) {
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'general') {
                Db::setSetting('retention_days', (string)max(30, min(3650, (int)($_POST['retention_days'] ?? 730))));
                Db::setSetting('visitor_recognition', isset($_POST['visitor_recognition']) ? '1' : '0');
                $ips = preg_split('~[\s,]+~', (string)($_POST['excluded_ips'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
                $ips = array_filter($ips, fn($ip) => filter_var(explode('/', $ip)[0], FILTER_VALIDATE_IP));
                Db::setSetting('excluded_ips', implode("\n", array_slice($ips, 0, 200)));
                Db::setSetting('backups_keep', (string)max(1, min(60, (int)($_POST['backups_keep'] ?? 7))));
                Db::setSetting('lazy_backup', isset($_POST['lazy_backup']) ? '1' : '0');
                if (UpdateCheck::supported()) Db::setSetting('update_check', isset($_POST['update_check']) ? '1' : '0');
                View::flash('Settings saved.');
            } elseif ($action === 'maintenance') {
                $log = Maintenance::run(true);
                View::flash('Maintenance done — ' . implode(' · ', $log));
            } elseif ($action === 'backup') {
                View::flash(Maintenance::backup());
            } elseif ($action === 'tg_connect') {
                $token = trim((string)($_POST['token'] ?? ''));
                try {
                    if (!Alerts::validToken($token)) throw new RuntimeException('That does not look like a bot token (format 123456789:AA…).');
                    $chat = Alerts::detectChat($token);
                    if (!$chat) throw new RuntimeException('Token works, but the bot has no messages yet: open your bot in Telegram, press Start, then click Connect again.');
                    Alerts::send('✅ Analytics alerts are connected. You will be told here when a website stops sending data.', $token, $chat['id']);
                    Db::setSetting('tg_token', $token);
                    Db::setSetting('tg_chat', $chat['id']);
                    View::flash('Telegram connected (' . $chat['name'] . '). A confirmation message was sent.');
                } catch (Throwable $e) { View::flash($e->getMessage(), 'err'); }
            } elseif ($action === 'tg_prefs') {
                Db::setSetting('alert_hours', (string)max(0, min(720, (int)($_POST['alert_hours'] ?? 24))));
                Db::setSetting('weekly_summary', isset($_POST['weekly_summary']) ? '1' : '0');
                View::flash('Alert settings saved.');
            } elseif ($action === 'tg_test') {
                try { Alerts::send('🔔 Test message from your analytics dashboard.'); View::flash('Test message sent.'); } catch (Throwable $e) { View::flash($e->getMessage(), 'err'); }
            } elseif ($action === 'tg_weekly') {
                try { Alerts::send(Alerts::weeklyText()); View::flash('Weekly summary sent.'); } catch (Throwable $e) { View::flash($e->getMessage(), 'err'); }
            } elseif ($action === 'tg_remove') {
                Db::setSetting('tg_token', ''); Db::setSetting('tg_chat', '');
                View::flash('Telegram disconnected.');
            } elseif ($action === 'geoip_mode') {
                $mode = (string)($_POST['geoip_auto'] ?? 'off');
                Db::setSetting('geoip_auto', in_array($mode, ['country', 'city'], true) ? $mode : 'off');
                if (!empty($_POST['update_now']) && GeoUpdate::mode() !== 'off') {
                    try { View::flash(GeoUpdate::run(true)); } catch (Throwable $e) { View::flash('GeoIP update failed: ' . $e->getMessage(), 'err'); }
                } else {
                    View::flash(GeoUpdate::mode() === 'off' ? 'Automatic GeoIP updates are off.' : 'Saved. The cron job will download the database (or click “Save and update now”).');
                }
            } elseif ($action === 'gsc_key') {
                try {
                    if (!Auth::confirmPassword((string)($_POST['password'] ?? ''))) throw new RuntimeException('Password incorrect.');
                    $f = $_FILES['key'] ?? null;
                    if (!$f || $f['error'] !== UPLOAD_ERR_OK || $f['size'] > 20000) throw new RuntimeException('Choose the service-account .json key file.');
                    $email = Gsc::saveKey((string)file_get_contents($f['tmp_name']));
                    // Auto-assign matching properties
                    $matched = 0;
                    try {
                        $props = Gsc::properties();
                        foreach (Sites::all() as $w) {
                            if (empty($w['gsc_property']) && ($g = Gsc::guessProperty($w['domain'], $props))) { Sites::setGscProperty((int)$w['id'], $g); $matched++; }
                        }
                        View::flash("Connected as $email. " . count($props) . ' Search Console propert' . (count($props) === 1 ? 'y' : 'ies') . " visible, $matched website(s) matched automatically. Click “Sync now” to import keywords.");
                    } catch (Throwable $e) {
                        View::flash("Key saved ($email), but Google refused the test: " . $e->getMessage(), 'warn');
                    }
                } catch (Throwable $e) { View::flash($e->getMessage(), 'err'); }
            } elseif ($action === 'rec_retention') {
                Db::setSetting('rec_retention_days', (string)max(1, min(365, (int)($_POST['rec_retention_days'] ?? 30))));
                View::flash('Saved. Recordings are kept ' . Db::setting('rec_retention_days', '30') . ' days.');
                $redirect(View::url(['p' => 'settings']) . '#recordings');
            } elseif ($action === 'rec_site' && ($ws = Sites::byId((int)($_POST['id'] ?? 0)))) {
                $pages = implode("\n", array_slice(array_filter(array_map('trim', preg_split('~[\r\n,]+~', (string)($_POST['rec_pages'] ?? ''))), fn($p) => $p !== '' && $p[0] === '/' && strlen($p) <= 200), 0, Recordings::MAX_PAGES));
                Db::get()->prepare('UPDATE websites SET rec_enabled = ?, rec_sample = ?, rec_pages = ?, rec_max_min = ? WHERE id = ?')
                    ->execute([isset($_POST['rec_enabled']) ? 1 : 0, max(1, min(100, (int)($_POST['rec_sample'] ?? 10))), $pages, max(1, min(30, (int)($_POST['rec_max_min'] ?? 10))), (int)$ws['id']]);
                Sites::clearCache();
                View::flash(isset($_POST['rec_enabled']) ? 'Recordings on for ' . $ws['name'] . '. They start within 10 minutes as visitors arrive.' : 'Recordings off for ' . $ws['name'] . '.');
                $redirect(View::url(['p' => 'settings']) . '#rec-' . (int)$ws['id']);
            } elseif ($action === 'rec_delete') {
                $which = (string)($_POST['site'] ?? '');
                if ($which === 'all') {
                    $n = Recordings::deleteAll();
                    View::flash('Deleted all ' . number_format($n) . ' recording' . ($n === 1 ? '' : 's') . ' from every website.');
                } elseif (($ws = Sites::byId((int)$which))) {
                    $n = (int)(Recordings::stats((int)$ws['id'])['n'] ?? 0);
                    Recordings::deleteSite((int)$ws['id']);
                    View::flash('Deleted ' . number_format($n) . ' recording' . ($n === 1 ? '' : 's') . ' of ' . $ws['name'] . '.');
                }
                $redirect(View::url(['p' => 'settings']) . '#recordings');
            } elseif ($action === 'gsc_remove') {
                Gsc::removeKey();
                View::flash('Search Console disconnected. Imported keyword data was kept.');
            } elseif ($action === 'gsc_sync') {
                @set_time_limit(0);
                $log = Gsc::syncAll();
                View::flash($log ? implode(' · ', $log) : 'No website has a Search Console property yet.', $log && str_contains(implode('', $log), 'failed') ? 'err' : 'ok');
            }
            $redirect(View::url(['p' => 'settings']));
        }
        $dbFile = (string)config('db_path');
        $backups = glob(storage_dir('backups') . '/analytics-*.sqlite') ?: [];
        rsort($backups);
        View::render('settings', [
            'title' => 'Settings', 'sites' => $sites, 'site' => $site, 'page' => 'settings',
            'dbSize' => (is_file($dbFile) ? filesize($dbFile) : 0) + (is_file($dbFile . '-wal') ? filesize($dbFile . '-wal') : 0),
            'events' => (int)Db::get()->query('SELECT COUNT(*) FROM events')->fetchColumn(),
            'geo' => Geo::file(), 'backups' => array_slice($backups, 0, 10),
        ]);
        break;

    case 'security':
        $me = Auth::currentUser();
        if ($isPost) {
            $action = (string)($_POST['action'] ?? '');
            $pw = (string)($_POST['password'] ?? '');
            if (in_array($action, ['2fa_start', '2fa_disable', 'recovery_new'], true) && !Auth::confirmPassword($pw)) {
                View::flash('Password incorrect.', 'err');
                $redirect(View::url(['p' => 'security']));
            }
            if ($action === 'session') {
                $m = (int)($_POST['session_months'] ?? 0);
                if (in_array($m, Auth::SESSION_MONTHS, true)) {
                    Db::setSetting('session_months', (string)$m);
                    View::flash('Saved. You stay signed in for ' . $m . ' month' . ($m === 1 ? '' : 's') . ' after signing in.');
                }
                $redirect('index.php?p=security#session');
            }
            if ($action === 'signout_others') {
                Auth::signOutOthers();
                View::flash('Every other browser is signed out. This one stays signed in.');
                $redirect('index.php?p=security#session');
            }
            if ($action === 'lockout') {
                [$alo, $ahi] = Auth::LOCK_ATTEMPTS; [$mlo, $mhi] = Auth::LOCK_MINUTES;
                $att = (int)($_POST['login_max_attempts'] ?? 0); $min = (int)($_POST['login_lock_minutes'] ?? 0);
                if ($att < $alo || $att > $ahi || $min < $mlo || $min > $mhi) {
                    View::flash("Attempts must be $alo–$ahi and minutes $mlo–$mhi.", 'err');
                } else {
                    Db::setSetting('login_max_attempts', (string)$att);
                    Db::setSetting('login_lock_minutes', (string)$min);
                    View::flash("Saved. After $att failed attempts, sign-in is blocked for $min minute" . ($min === 1 ? '' : 's') . '.');
                }
                $redirect('index.php?p=security#lockout');
            }
            if ($action === 'password') {
                $uid = (int)$_SESSION['uid'];
                $st = Db::get()->prepare('SELECT password_hash FROM admin_users WHERE id = ?'); $st->execute([$uid]);
                $cur = (string)$st->fetchColumn();
                $new = (string)($_POST['new_password'] ?? '');
                if (!password_verify((string)($_POST['current_password'] ?? ''), $cur)) View::flash('Current password is incorrect.', 'err');
                elseif (strlen($new) < 10) View::flash('The new password must be at least 10 characters.', 'err');
                elseif ($new !== ($_POST['new_password2'] ?? '')) View::flash('The new passwords do not match.', 'err');
                else {
                Db::get()->prepare('UPDATE admin_users SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $uid]);
                Db::setSetting('password_changed_at', (string)time());
                Auth::refreshFingerprint();
                View::flash('Password changed. Every other signed-in browser has been signed out.');
                }
                $redirect(View::url(['p' => 'security']) . '#password');
            }
            if ($action === '2fa_start') {
                $_SESSION['totp_setup'] = Totp::newSecret();
            } elseif ($action === '2fa_confirm' && isset($_SESSION['totp_setup'])) {
                $step = Totp::verify($_SESSION['totp_setup'], (string)($_POST['code'] ?? ''));
                if ($step === null) {
                    View::flash('That code did not match. Check the time on your phone and try the next code.', 'err');
                } else {
                    [$plain, $hashes] = Totp::recoveryCodes();
                    Db::get()->prepare('UPDATE admin_users SET totp_secret = ?, totp_last = ?, recovery_codes = ? WHERE id = ?')
                        ->execute([$_SESSION['totp_setup'], $step, $hashes, $me['id']]);
                    unset($_SESSION['totp_setup']);
                    $_SESSION['show_recovery'] = $plain;
                    View::flash('Two-factor sign-in is on. Save your recovery codes now.');
                    app_log('2FA enabled');
                }
            } elseif ($action === '2fa_cancel') {
                unset($_SESSION['totp_setup']);
            } elseif ($action === '2fa_disable') {
                Db::get()->prepare('UPDATE admin_users SET totp_secret = NULL, totp_last = 0, recovery_codes = NULL WHERE id = ?')->execute([$me['id']]);
                View::flash('Two-factor sign-in turned off.', 'warn');
                app_log('2FA disabled');
            } elseif ($action === 'recovery_new' && !empty($me['totp_secret'])) {
                [$plain, $hashes] = Totp::recoveryCodes();
                Db::get()->prepare('UPDATE admin_users SET recovery_codes = ? WHERE id = ?')->execute([$hashes, $me['id']]);
                $_SESSION['show_recovery'] = $plain;
                View::flash('New recovery codes generated. The old ones no longer work.');
            } elseif ($action === 'delete_installer') {
                if (is_file(APP_ROOT . '/public/install.php') && @unlink(APP_ROOT . '/public/install.php')) View::flash('install.php deleted.');
                else View::flash('Could not delete install.php — remove it over SFTP.', 'err');
            }
            $redirect(View::url(['p' => 'security']));
        }
        $recovery = $_SESSION['show_recovery'] ?? null;
        unset($_SESSION['show_recovery']);
        $me = Auth::currentUser();
        View::render('security', ['title' => 'Security', 'sites' => $sites, 'site' => $site, 'page' => 'security', 'me' => $me,
            'checks' => Security::checks(), 'setup' => $_SESSION['totp_setup'] ?? null, 'recovery' => $recovery,
            'codesLeft' => count(json_decode((string)($me['recovery_codes'] ?? '[]'), true) ?: []),
            'prevLogin' => $_SESSION['prev_login'] ?? null]);
        break;

    case 'notices':   // the bell's announcements: mark read / dismiss
        if ($isPost) {
            $act = (string)($_POST['action'] ?? '');
            if ($act === 'read') Announcements::markAllRead();
            elseif ($act === 'dismiss') Announcements::dismiss((int)($_POST['id'] ?? 0));
            if (($_POST['ajax'] ?? '') === '1') { http_response_code(204); exit; }
        }
        $back = (string)($_POST['back'] ?? '');
        $redirect(preg_match('~^index\.php(\?[^\s<>"\\\\]*)?$~', $back) ? $back : View::url(['p' => 'overview']));

    case 'updates':
        $pending = Updater::dir() . '/pending.zip';
        if ($isPost) {
            $action = (string)($_POST['action'] ?? '');
            try {
                if ($action === 'upload') {
                    if (!Auth::confirmPassword((string)($_POST['password'] ?? ''))) throw new RuntimeException('Password incorrect.');
                    $f = $_FILES['package'] ?? null;
                    if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
                        $code = (int)($f['error'] ?? 4);
                        throw new RuntimeException($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE
                            ? 'The file is larger than PHP allows (upload_max_filesize = ' . ini_get('upload_max_filesize') . ').' : 'Choose an update .zip file.');
                    }
                    if ($f['size'] > 30 * 1048576) throw new RuntimeException('Update packages are limited to 30 MB.');
                    if (!move_uploaded_file($f['tmp_name'], $pending)) throw new RuntimeException('Could not save the upload in storage/updates.');
                    try { Updater::inspect($pending); } catch (Throwable $e) { @unlink($pending); throw $e; }
                } elseif ($action === 'check') {
                    try { Announcements::run(true); } catch (Throwable $e) { /* offline is fine */ }
                    $r = UpdateCheck::run(true);
                    View::flash(UpdateCheck::available() ? 'A new version is available.' : (str_contains($r, 'no answer') ? 'The check failed: ' . UpdateCheck::lastError() : 'You have the newest version.'), str_contains($r, 'no answer') ? 'err' : 'ok');
                } elseif ($action === 'auto') {
                    // One click: download, check the signature, back up files and database, install.
                    if (!Auth::confirmPassword((string)($_POST['password'] ?? ''))) throw new RuntimeException('Password incorrect.');
                    $pkg = UpdateCheck::download();
                    Updater::apply($pending);
                    @unlink($pending);
                    Updater::prune(5);
                    View::flash('Updated to version ' . $pkg['manifest']['version'] . '. Files and database were backed up first; use “Roll back” below if anything looks wrong.');
                } elseif ($action === 'install' && is_file($pending)) {
                    $id = Updater::apply($pending);
                    @unlink($pending);
                    Updater::prune(5);
                    View::flash('Update installed. If anything looks wrong, use “Roll back” below.');
                } elseif ($action === 'discard') {
                    @unlink($pending);
                } elseif ($action === 'rollback') {
                    if (!Auth::confirmPassword((string)($_POST['password'] ?? ''))) throw new RuntimeException('Password incorrect.');
                    $meta = Updater::rollback((string)($_POST['id'] ?? ''));
                    View::flash('Rolled back to version ' . $meta['from'] . '. Your data was not touched.');
                }
            } catch (Throwable $e) {
                View::flash($e->getMessage(), 'err');
            }
            $redirect(View::url(['p' => 'updates']));
        }
        try { UpdateCheck::run(); Announcements::run(); } catch (Throwable $e) { /* offline is fine */ }
        $preview = null;
        if (is_file($pending)) {
            try { $preview = Updater::inspect($pending); } catch (Throwable $e) { @unlink($pending); View::flash($e->getMessage(), 'err'); }
        }
        View::render('updates', ['title' => 'Updates', 'sites' => $sites, 'site' => $site, 'page' => 'updates',
            'preview' => $preview, 'blocked' => Updater::available(), 'backups' => Updater::backups(), 'history' => Updater::history()]);
        break;

    default:
        http_response_code(404);
        View::render('notfound', ['title' => 'Not found', 'sites' => $sites, 'site' => $site, 'page' => '']);
}
