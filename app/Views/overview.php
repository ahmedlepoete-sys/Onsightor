<?php
/** @var array $site @var Range $range @var Stats $st @var array $kpi @var array $series @var array $filters */
$f = $range->from; $t = $range->to;
$more = fn(string $r, string $tab) => View::here(['p' => 'report', 'r' => $r, 'tab' => $tab]);
$L = 8;   // same number of rows in every card, so cards side by side line up
$noData = $kpi['pageviews'] === 0 && $kpi['visitors'] === 0;
$countries = $st->report('countries', $f, $t, 250);
require __DIR__ . '/_toolbar.php';
?>
<?php if ($noData && !$site['last_event_at']): ?>
  <div class="flash warn">No data received yet for <?= h($site['domain']) ?>. <a href="<?= View::url(['p' => 'website', 'id' => $site['id']]) ?>">Get the tracking code</a>.</div>
<?php endif; ?>

<?php require __DIR__ . '/_kpis.php'; ?>
<?php if (!$filters): ?><p class="sub hint">Tip: click any row below to filter the whole dashboard by it.</p><?php endif; ?>

<?php
// Cards in order of importance; optional ones are skipped and the rest are paired automatically.
$cards = [];
$cards[] = View::card('Top pages', 'pages', $st->report('pages', $f, $t, $L), ['visitors' => 'Visitors', 'pageviews' => 'Views'], ['more' => $more('pages', 'pages')]);
$cards[] = View::card('Sources', 'sources', $st->report('sources', $f, $t, $L), ['sessions' => 'Visits', 'bounce_rate' => 'Bounce'], ['more' => $more('sources', 'sources')]);

$goalsO = Goals::all((int)$site['id']);
if ($goalsO) {
    $gRows = [];
    foreach ($goalsO as $g) { $gs = $st->goalSummary($g, $f, $t); $gRows[] = ['label' => $g['name'], 'id' => $g['id'], 'conversions' => $gs['conversions'], 'rate' => $gs['rate']]; }
    usort($gRows, fn($a, $b) => $b['conversions'] <=> $a['conversions']);
    $cards[] = View::card('Goals', '_none', array_slice($gRows, 0, $L), ['conversions' => 'Conv.', 'rate' => 'Rate'], ['more' => $more('goals', 'goals'),
        'fmt' => fn($r) => '<a href="' . h(View::here(['p' => 'report', 'r' => 'goals', 'goal' => $r['id']])) . '">🎯 ' . h($r['label']) . '</a>']);
}
if (has_premium() && !empty($site['gsc_property'])) {
    $ssO = new SearchStats((int)$site['id'], new DateTimeZone($site['timezone']), $filters);
    $cards[] = View::card('Search keywords (Google)', 'queries', $ssO->report('queries', $f, $t, $L), ['clicks' => 'Clicks', 'position' => 'Position'],
        ['more' => $more('search', 'queries'), 'empty' => $ssO->hasData() ? 'No search clicks in this period.' : 'Not synced yet — Settings → Search Console → Sync now.']);
}
$cards[] = View::card('Channels', 'channels', $st->report('channels', $f, $t, $L), ['sessions' => 'Visits', 'bounce_rate' => 'Bounce'], ['more' => $more('sources', 'channels')]);
$cards[] = View::card('AI assistants', 'ai', $st->report('ai', $f, $t, $L), ['sessions' => 'Visits', 'visitors' => 'Visitors'], ['more' => $more('sources', 'ai'), 'empty' => 'No visits from ChatGPT, Claude, Gemini, Perplexity… in this period.']);
foreach (array_chunk($cards, 2) as $pair) echo '<div class="grid">' . implode('', $pair) . '</div>';
?>

<div class="grid map-grid">
  <section class="card pad-s map-card">
    <header class="card-h"><h3>Visitors by country</h3><a class="more inline" href="<?= h($more('locations', 'countries')) ?>">Locations report</a></header>
    <?= View::worldMap($countries) ?>
  </section>
  <?= View::card('Countries', 'countries', array_slice($countries, 0, 10), ['visitors' => 'Visitors', 'sessions' => 'Visits'], ['more' => $more('locations', 'countries')]) ?>
</div>

<div class="grid three">
  <?= View::card('Devices', 'devices', $st->report('devices', $f, $t, 5), ['visitors' => 'Visitors'], ['more' => $more('devices', 'devices')]) ?>
  <?= View::card('Browsers', 'browsers', $st->report('browsers', $f, $t, 5), ['visitors' => 'Visitors'], ['more' => $more('devices', 'browsers')]) ?>
  <?= View::card('Operating systems', 'os', $st->report('os', $f, $t, 5), ['visitors' => 'Visitors'], ['more' => $more('devices', 'os')]) ?>
</div>

<?php
$cards = [
    View::card('Landing pages', 'entry', $st->report('entry', $f, $t, $L), ['sessions' => 'Entries', 'bounce_rate' => 'Bounce'], ['more' => $more('pages', 'entry')]),
    View::card('Referring sites', 'referrers', $st->report('referrers', $f, $t, $L), ['sessions' => 'Visits', 'bounce_rate' => 'Bounce'], ['more' => $more('sources', 'referrers')]),
    View::card('Custom events', 'events', $st->report('events', $f, $t, $L), ['events' => 'Events', 'visitors' => 'Visitors', 'conv' => 'Conv.'], ['more' => $more('events', 'events'), 'empty' => 'No events yet. Use Analytics.track("name") on your site.']),
    View::card('UTM campaigns', 'campaigns', $st->report('campaigns', $f, $t, $L), ['sessions' => 'Visits', 'visitors' => 'Visitors'], ['more' => $more('campaigns', 'campaigns'), 'empty' => 'No campaign traffic. Add ?utm_campaign=… to your links.']),
];
foreach (array_chunk($cards, 2) as $pair) echo '<div class="grid">' . implode('', $pair) . '</div>';
?>
<p class="sub">More in the reports: exit pages, page titles and scroll depth (Pages), cities (Locations), screen sizes (Devices), downloads and 404s (Events).</p>
