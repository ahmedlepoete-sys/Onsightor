<?php
/** @var array $site @var SearchStats $ss @var array $skpi @var array $sprev @var array $sseries @var Range $range @var array $filters @var string $tab @var array $report @var string $search */
$f = $range->from; $t = $range->to;
require __DIR__ . '/_toolbar.php';
$unsupported = $ss->unsupportedFilters($filters);
$cols = ['clicks' => 'Clicks', 'impressions' => 'Impressions', 'ctr' => 'CTR', 'position' => 'Position'];
?>
<?php if (!Gsc::configured()): ?>
  <section class="card pad">
    <h2>Connect Google Search Console</h2>
    <p>See the keywords people type in Google before visiting your sites: clicks, impressions, click-through rate and average position.</p>
    <p><a class="btn primary" href="<?= View::url(['p' => 'settings']) ?>#gsc">Set it up in Settings</a></p>
  </section>
<?php elseif (empty($site['gsc_property'])): ?>
  <section class="card pad">
    <h2>Choose the Search Console property for <?= h($site['domain']) ?></h2>
    <p><a class="btn primary" href="<?= View::url(['p' => 'website', 'id' => $site['id']]) ?>#gsc">Choose property</a></p>
  </section>
<?php else: ?>
  <?php if ($site['gsc_error']): ?><div class="flash err">Last sync failed: <?= h($site['gsc_error']) ?></div><?php endif; ?>
  <?php if (!$ss->hasData()): ?>
    <div class="flash warn">No keyword data imported yet. Go to Settings → Search Console → <strong>Sync now</strong> (the first import fetches up to 16 months and can take a minute).</div>
  <?php endif; ?>
  <?php if ($unsupported): ?>
    <div class="flash warn">Google's data has no <?= h(implode(', ', array_map(fn($k) => strtolower(Stats::FILTERS[$k]), array_keys($unsupported)))) ?>, so those filters are ignored here. Keyword, page, country and device filters apply.</div>
  <?php endif; ?>

  <section class="kpis four compact" aria-label="Key figures" tabindex="0">
    <div class="kpi"><span class="k-l">Clicks</span><span class="k-v"><?= View::num($skpi['clicks']) ?></span><?= View::change($skpi['clicks'], $sprev['clicks']) ?></div>
    <div class="kpi"><span class="k-l">Impressions</span><span class="k-v"><?= View::num($skpi['impressions']) ?></span><?= View::change($skpi['impressions'], $sprev['impressions']) ?></div>
    <div class="kpi" title="Clicks ÷ impressions"><span class="k-l">CTR</span><span class="k-v"><?= number_format($skpi['ctr'], 1) ?>%</span><?= View::change($skpi['ctr'], $sprev['ctr']) ?></div>
    <div class="kpi" title="Average ranking in Google results (lower is better)"><span class="k-l">Avg. position</span><span class="k-v"><?= number_format($skpi['position'], 1) ?></span><?= View::change($skpi['position'], $sprev['position'], true) ?></div>
  </section>
  <p class="sub">Source: Google Search Console · synced <?= h(View::ago((int)$site['gsc_synced_at'])) ?> · data up to <?= h((string)$site['gsc_synced_until']) ?> (Google reports with ~2 days delay).</p>
  <section class="card chart-card">
    <div class="legend"><span class="sw vi"></span>Clicks <span class="sw pv"></span>Impressions</div>
    <?= View::chart($sseries, ['Clicks', 'Impressions'], $chartNotes ?? []) ?>
    <?php require __DIR__ . '/_notes.php'; ?>
  </section>

  <section class="card report">
    <nav class="tabs">
      <?php foreach ($report[1] as $k => $label): ?>
        <a href="<?= h(View::here(['tab' => $k, 'q' => null])) ?>" class="<?= $k === $tab ? 'on' : '' ?>"<?= $k === $tab ? ' aria-current="true"' : '' ?>><?= h($label) ?></a>
      <?php endforeach; ?>
    </nav>
    <?php
    $opps = $tab === 'opportunities';
    $dim = $opps ? 'queries' : $tab;
    $defSort = $opps ? 'impressions' : 'clicks';
    $sort = in_array($_GET['sort'] ?? '', SearchStats::SORTS, true) ? $_GET['sort'] : $defSort;
    $dir = in_array($_GET['dir'] ?? '', ['asc', 'desc'], true) ? $_GET['dir'] : ($sort === 'label' || $sort === 'position' ? 'asc' : 'desc');
    $rows = $opps ? $ss->opportunities($f, $t, 100, $sort, $dir) : $ss->report($tab, $f, $t, 200, $search, $sort, $dir);
    // like Search Console: first click sorts the useful way (most clicks first, best position first), second click reverses
    $sortLink = function (string $key) use ($sort, $dir) {
        $first = $key === 'label' || $key === 'position' ? 'asc' : 'desc';
        return View::here(['sort' => $key, 'dir' => $key === $sort ? ($dir === 'desc' ? 'asc' : 'desc') : $first]);
    };
    $arrow = fn(string $key) => $key === $sort ? '<span class="sort-ind" aria-hidden="true">' . ($dir === 'desc' ? '▼' : '▲') . '</span>' : '';
    $ariaSort = fn(string $key) => $key === $sort ? ' aria-sort="' . ($dir === 'desc' ? 'descending' : 'ascending') . '"' : '';
    $filterKey = SearchStats::DIMS[$dim][1];
    if (isset($filters[$filterKey])) $filterKey = null;
    $barKey = $opps ? 'impressions' : 'clicks';
    $max = 0; foreach ($rows as $row) $max = max($max, (float)$row[$barKey]);
    ?>
    <?php if ($opps): ?>
      <p class="sub pad">Keywords where you rank just off page one (positions 8–20) with the most impressions — improving these pages usually brings the quickest extra clicks.</p>
    <?php else: ?>
    <form method="get" action="index.php" class="search">
      <?php foreach (['p', 'site', 'r', 'tab', 'range', 'from', 'to'] as $k): if (!empty(View::$ctx[$k])): ?>
        <input type="hidden" name="<?= $k ?>" value="<?= h((string)View::$ctx[$k]) ?>">
      <?php endif; endforeach; ?>
      <?php if (isset($_GET['sort']) && in_array($_GET['sort'], SearchStats::SORTS, true)): ?><input type="hidden" name="sort" value="<?= h($_GET['sort']) ?>"><?php endif; ?>
      <?php if (in_array($_GET['dir'] ?? '', ['asc', 'desc'], true)): ?><input type="hidden" name="dir" value="<?= h($_GET['dir']) ?>"><?php endif; ?>
      <?= View::filterInputs() ?>
      <input type="search" name="q" value="<?= h($search) ?>" placeholder="Search <?= h(strtolower($report[1][$tab])) ?>…" aria-label="Search">
      <?php if ($search !== ''): ?><a class="sub clear-q" href="<?= h(View::here(['q' => null])) ?>">Clear</a><?php endif; ?>
    </form>
    <?php endif; ?>
    <?php if (!$rows): ?>
      <p class="empty pad"><?= $search !== '' ? 'Nothing matches “' . h($search) . '”.' : 'No data for this period.' ?></p>
    <?php else: ?>
    <div class="tbl-wrap"><table class="tbl big">
      <thead><tr><th<?= $ariaSort('label') ?>><a class="sort" data-key="label" href="<?= h($sortLink('label')) ?>"><?= $arrow('label') ?><?= h($opps ? 'Keyword' : $report[1][$tab]) ?></a></th>
        <?php foreach ($cols as $k => $c): ?><th class="r"<?= $ariaSort($k) ?>><a class="sort" data-key="<?= h($k) ?>" href="<?= h($sortLink($k)) ?>" title="Sort by <?= h(strtolower($c)) ?>"><?= $arrow($k) ?><?= h($c) ?></a></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach ($rows as $row): $w = $max > 0 ? round((float)$row[$barKey] / $max * 100, 1) : 0; $label = View::label($dim, $row); ?>
        <tr>
          <td class="lbl-cell"><div class="bar" style="width:<?= $w ?>%"></div>
            <?php if ($filterKey):
              // Like Search Console: a page, country or device opens its keywords; a keyword opens its pages.
              $next = $dim === 'queries' ? (!isset($filters['page']) ? ['tab' => 'gscpages'] : []) : ['tab' => 'queries'];
              $hint = $dim === 'queries' ? 'See the pages for this keyword' : 'See the keywords for this ' . ['gscpages' => 'page', 'gsccountries' => 'country', 'gscdevices' => 'device'][$dim]; ?>
              <a class="filt" href="<?= h(View::addFilter($filterKey, (string)$row['label'], $next + ['sort' => null, 'dir' => null])) ?>" title="<?= h($hint) ?>"><?= $label ?></a>
            <?php else: ?><span><?= $label ?></span><?php endif; ?>
            <?php if ($dim === 'queries'): ?><a class="ext" href="https://www.google.com/search?q=<?= rawurlencode((string)$row['label']) ?>" target="_blank" rel="noopener noreferrer" title="Search on Google">↗</a>
            <?php elseif ($dim === 'gscpages'): ?><a class="ext" href="<?= h('https://' . $site['domain'] . $row['label']) ?>" target="_blank" rel="noopener noreferrer" title="Open page">↗</a><?php endif; ?>
          </td>
          <?php foreach ($cols as $k => $c): ?><td class="r num"><?= View::fmtValue($k, $row[$k]) ?></td><?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </section>
  <p class="sub">Tip: click a keyword to see which pages rank for it; click a page, country or device to see its keywords. Use your browser's Back button to return. Google hides very rare keywords for privacy, so keyword totals are a bit lower than the totals above.</p>
<?php endif; ?>
