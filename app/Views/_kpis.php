<?php
/** @var array $kpi @var array $prev @var array $series @var Range $range @var array $site */
$when = match ($range->key) {
    'today' => 'today', 'yesterday' => 'yesterday', 'month' => 'this month', 'lastmonth' => 'last month',
    'custom' => 'between ' . $range->label,
    default => 'in the ' . lcfirst(Range::PRESETS[$range->key] ?? $range->label),
};
$before = match ($range->key) {
    'today' => 'than yesterday', 'yesterday' => 'than the day before', 'month', 'lastmonth' => 'than the month before',
    '7d' => 'than the 7 days before', '30d' => 'than the 30 days before', '90d' => 'than the 90 days before', '12m' => 'than the year before',
    default => 'than the period before',
};
$v = (int)$kpi['visitors']; $pv = (int)$prev['visitors'];
$trend = '';
if ($pv > 0) {
    $pct = (int)round(($v - $pv) / $pv * 100);
    $trend = abs($pct) < 1 ? ', about the same as before' : ', ' . abs($pct) . '% ' . ($pct > 0 ? 'more' : 'fewer') . ' ' . $before;
} elseif ($v > 0) {
    $trend = ', the first visits we have for this period';
}
$who = !empty($filters) ? 'visitors matching your filters' : ($v === 1 ? 'visitor' : 'visitors');
$compact = !empty($compactKpis);
$small = [
    ['Pageviews', View::num($kpi['pageviews']), View::change($kpi['pageviews'], $prev['pageviews']), ''],
    ['Visits', View::num($kpi['sessions']), View::change($kpi['sessions'], $prev['sessions']), 'Visits, split after 30 minutes of inactivity.'],
    ['Bounce rate', $kpi['bounce_rate'] . '%', View::change($kpi['bounce_rate'], $prev['bounce_rate'], true), 'Visits with one pageview and no other event.'],
    ['Time per visit', View::duration($kpi['avg_duration']), View::change($kpi['avg_duration'], $prev['avg_duration']), 'Average time the page was visible, per visit.'],
    ['Pages per visit', number_format($kpi['pages_per_session'], 2), View::change($kpi['pages_per_session'], $prev['pages_per_session']), ''],
];
?>
<section class="hero<?= $compact ? ' compact' : '' ?>" aria-label="Traffic summary">
  <p class="hero-line" title="Distinct visitors per day, summed over the period (estimate — see README).">
    <span class="hero-n"><?= View::num($v) ?></span>
    <span class="hero-txt"><?= h($who) ?> came to <?= h($site['name'] ?? 'this site') ?> <?= h($when) ?><?= h($trend) ?>.</span>
  </p>
  <dl class="kpis"<?= $compact ? ' tabindex="0" aria-label="Key figures"' : '' ?>>
    <?php foreach ($small as [$label, $value, $chg, $help]): ?>
      <div class="kpi" <?= $help ? 'title="' . h($help) . '"' : '' ?>><dt class="k-l"><?= h($label) ?></dt><dd class="k-v"><?= $value ?> <?= $chg ?></dd></div>
    <?php endforeach; ?>
  </dl>
</section>
<section class="chart-card" aria-label="Visitors and pageviews over time">
  <div class="legend"><span class="sw vi"></span>Visitors <span class="sw pv"></span>Pageviews</div>
  <?= View::chart($series, ['Visitors', 'Pageviews'], $chartNotes ?? []) ?>
  <?php require __DIR__ . '/_notes.php'; ?>
</section>
