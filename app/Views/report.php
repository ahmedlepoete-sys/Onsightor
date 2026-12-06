<?php
/**
 * Full report page: KPIs + chart (filtered), tabs for the report's dimensions, a searchable table
 * of up to 200 rows. Clicking a row filters every report by it.
 * @var string $r @var string $tab @var array $report @var Stats $st @var Range $range @var array $filters @var string $search
 */
$f = $range->from; $t = $range->to;
$type = Stats::DIMS[$tab][0];
$cols = match ($type) {
    'pv' => ['pageviews' => 'Pageviews', 'unique_pv' => 'Unique pageviews', 'visitors' => 'Unique visitors', 'engaged' => 'Avg. time on page', 'scroll' => 'Avg. scroll'],
    's'  => ['sessions' => 'Visits', 'visitors' => 'Unique visitors', 'actions' => 'Actions', 'apv' => 'Actions per visit', 'duration' => 'Avg. time on website', 'bounce_rate' => 'Bounce rate'],
    default => ['events' => 'Events', 'visitors' => 'Unique visitors', 'conv' => 'Conversion'],
};
$sort = (string)($_GET['sort'] ?? '');
if (!in_array($sort, Stats::SORTS[$type], true)) $sort = Stats::SORTS[$type][0];
$dir = ($_GET['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
$perPage = (int)($_GET['n'] ?? 50);
if (!in_array($perPage, [10, 25, 50, 100, 250, 500], true)) $perPage = 50;
$total = $st->reportCount($tab, $f, $t, $search);
$pageNo = max(1, min((int)($_GET['pg'] ?? 1), max(1, (int)ceil($total / $perPage))));
$rows = $st->report($tab, $f, $t, $perPage, $search, $sort, $dir, ($pageNo - 1) * $perPage);
$visitsKey = in_array($type, ['s', 'pv'], true) ? Stats::DIMS[$tab][2] : ($tab === 'events' ? 'event' : null);
$sortLink = function (string $key) use ($sort, $dir) {
    $newDir = $key === $sort ? ($dir === 'desc' ? 'asc' : 'desc') : ($key === 'label' ? 'asc' : 'desc');
    return View::here(['sort' => $key, 'dir' => $newDir, 'pg' => null]);
};
$arrow = fn(string $key) => $key === $sort ? '<span class="sort-ind" aria-hidden="true">' . ($dir === 'desc' ? '▼' : '▲') . '</span>' : '';
$ariaSort = fn(string $key) => $key === $sort ? ' aria-sort="' . ($dir === 'desc' ? 'descending' : 'ascending') . '"' : '';
$filterKey = Stats::DIMS[$tab][2];
if ($filterKey && isset($filters[$filterKey])) $filterKey = null;
$first = array_key_first($cols);
$max = 0; foreach ($rows as $row) $max = max($max, (float)$row[$first]);
require __DIR__ . '/_toolbar.php';
$compactKpis = true;
require __DIR__ . '/_kpis.php';
?>
<?php if ($r === 'locations'): ?>
<section class="card pad-s map-card">
  <header class="card-h"><h3>Visitors by country</h3><span class="sub">Click a country to filter</span></header>
  <?= View::worldMap($st->report('countries', $f, $t, 250)) ?>
</section>
<?php endif; ?>

<section class="card report">
  <nav class="tabs">
    <?php foreach ($report[1] as $k => $label): ?>
      <a href="<?= h(View::here(['tab' => $k, 'q' => null])) ?>" class="<?= $k === $tab ? 'on' : '' ?>"<?= $k === $tab ? ' aria-current="true"' : '' ?>><?= h($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <form method="get" action="index.php" class="search">
    <?php foreach (['p', 'site', 'r', 'tab', 'range', 'from', 'to'] as $k): if (!empty(View::$ctx[$k])): ?>
      <input type="hidden" name="<?= $k ?>" value="<?= h((string)View::$ctx[$k]) ?>">
    <?php endif; endforeach; ?>
    <?= View::filterInputs() ?>
    <input type="search" name="q" value="<?= h($search) ?>" placeholder="Search <?= h(strtolower($report[1][$tab])) ?>…" aria-label="Search">
    <?php if ($search !== ''): ?><a class="sub clear-q" href="<?= h(View::here(['q' => null])) ?>">Clear</a><?php endif; ?>
  </form>
  <?php if (!$rows): ?>
    <p class="empty pad"><?= $search !== '' ? 'Nothing matches “' . h($search) . '”.' : 'No data for this period.' ?></p>
  <?php else: ?>
  <div class="tbl-wrap">
  <table class="tbl big">
    <thead><tr><th<?= $ariaSort('label') ?>><a class="sort" data-key="label" href="<?= h($sortLink('label')) ?>"><?= $arrow('label') ?><?= h($report[1][$tab]) ?></a></th><th class="icons-h"></th>
      <?php foreach ($cols as $k => $c): ?><th class="r"<?= $ariaSort($k) ?>><a class="sort" data-key="<?= h($k) ?>" href="<?= h($sortLink($k)) ?>" title="Sort by <?= h(strtolower($c)) ?>"><?= $arrow($k) ?><?= h($c) ?></a></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($rows as $row):
        $w = $max > 0 ? round((float)$row[$first] / $max * 100, 1) : 0;
        $label = View::label($tab, $row);
        $clickable = $filterKey && $row['label'] !== null && $row['label'] !== '(none)'; ?>
      <tr>
        <td class="lbl-cell"><div class="bar" style="width:<?= $w ?>%"></div>
          <?php if ($clickable): ?><a href="<?= h(View::addFilter($filterKey, (string)$row['label'])) ?>" title="Filter by this"><?= $label ?></a>
          <?php else: ?><span><?= $label ?></span><?php endif; ?>
          <?php if (in_array($tab, ['pages', 'entry', 'exit'], true)): ?>
            <a class="ext" href="<?= h('https://' . $site['domain'] . $row['label']) ?>" target="_blank" rel="noopener noreferrer" title="Open page">↗</a>
          <?php elseif (in_array($tab, ['outbound', 'downloads'], true) && preg_match('~^https?://~', (string)$row['label'])): ?>
            <a class="ext" href="<?= h((string)$row['label']) ?>" target="_blank" rel="noopener noreferrer" title="Open link">↗</a>
          <?php endif; ?>
        </td>
        <td class="row-icons">
          <?php if ($visitsKey && $row['label'] !== null && $row['label'] !== '(none)' && !isset($filters[$visitsKey])): ?>
            <a href="<?= h(View::addFilter($visitsKey, (string)$row['label'], ['p' => 'visits', 'r' => null, 'tab' => null, 'q' => null, 'sort' => null, 'dir' => null, 'pg' => null, 'n' => null])) ?>" title="Visits log for this row" aria-label="Visits log for <?= h(strip_tags((string)$row['label'])) ?>" class="ico">
              <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><rect x="2" y="2" width="12" height="12" rx="2" fill="none" stroke="currentColor" stroke-width="1.4"/><circle cx="8" cy="6.5" r="2" fill="none" stroke="currentColor" stroke-width="1.4"/><path d="M4.5 12c.6-1.8 2-2.6 3.5-2.6s2.9.8 3.5 2.6" fill="none" stroke="currentColor" stroke-width="1.4"/></svg></a>
          <?php endif; ?>
          <?php if ($clickable): ?>
            <a href="<?= h(View::addFilter($filterKey, (string)$row['label'], ['p' => 'overview', 'r' => null, 'tab' => null, 'q' => null, 'sort' => null, 'dir' => null, 'pg' => null, 'n' => null])) ?>" title="Trend and full dashboard for this row" aria-label="Trend and dashboard for <?= h(strip_tags((string)$row['label'])) ?>" class="ico">
              <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M2 12l4-4 3 3 5-6" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/><path d="M10 5h4v4" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg></a>
          <?php endif; ?>
        </td>
        <?php foreach ($cols as $k => $c): ?><td class="r num"><?= View::fmtValue($k, $row[$k] ?? '') ?></td><?php endforeach; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <div class="pager">
    <span class="sub"><?= number_format(($pageNo - 1) * $perPage + 1) ?>–<?= number_format(min($total, $pageNo * $perPage)) ?> of <?= number_format($total) ?></span>
    <span class="pager-nav">
      <?php if ($pageNo > 1): ?><a class="btn sm" href="<?= h(View::here(['pg' => $pageNo - 1])) ?>">‹ Previous</a><?php endif; ?>
      <?php if ($pageNo * $perPage < $total): ?><a class="btn sm" href="<?= h(View::here(['pg' => $pageNo + 1])) ?>">Next ›</a><?php endif; ?>
    </span>
    <form method="get" action="index.php" class="inline">
      <?php foreach (View::$ctx as $k => $v): if ($k === 'f' || $k === 'n' || $k === 'pg' || $v === null || $v === '') continue; ?><input type="hidden" name="<?= h($k) ?>" value="<?= h((string)$v) ?>"><?php endforeach; ?>
      <?= View::filterInputs() ?>
      <select name="n" data-autosubmit aria-label="Rows per page"><?php foreach ([10, 25, 50, 100, 250, 500] as $nn): ?><option <?= $nn === $perPage ? 'selected' : '' ?>><?= $nn ?></option><?php endforeach; ?></select>
    </form>
  </div>
  <?php endif; ?>
</section>

<?php if ($r === 'pages'): $scroll = $st->scrollDepth($f, $t); $tot = (int)($scroll['total'] ?? 0); ?>
<section class="card list half">
  <header><h3>Scroll depth</h3><div class="cols"><span>Of views</span></div></header>
  <?php if (!$tot): ?><p class="empty">No data for this period.</p><?php else: ?>
  <ol><?php foreach ([25, 50, 75, 100] as $m): $pc = round((int)$scroll['s' . $m] / $tot * 100); ?>
    <li><div class="row"><div class="bar" style="width:<?= $pc ?>%"></div><span class="lbl">Reached <?= $m ?>% of the page</span><span class="val"><?= $pc ?>%</span></div></li>
  <?php endforeach; ?></ol>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($r === 'campaigns' && $rows): $camp = $st->campaigns($f, $t, 100, $search); ?>
<section class="card list wide">
  <header><h3>Campaign × source × medium</h3></header>
  <div class="tbl-wrap"><table class="tbl">
    <thead><tr><th>Campaign</th><th>Source</th><th>Medium</th><th class="r">Sessions</th><th class="r">Visitors</th><th class="r">Pageviews</th></tr></thead>
    <tbody><?php foreach ($camp as $c): ?>
      <tr><td><?= h($c['label']) ?></td><td><?= h($c['utm_source']) ?></td><td><?= h($c['utm_medium']) ?></td>
      <td class="r"><?= View::num($c['sessions']) ?></td><td class="r"><?= View::num($c['visitors']) ?></td><td class="r"><?= View::num($c['pageviews']) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
</section>
<?php endif; ?>
