<?php /** @var array $rows @var array $tot @var string $rangeLabel */ ?>
<div class="top"><div><h1>All websites</h1><span class="sub">Last 30 days compared with the 30 days before · live = last 5 minutes</span></div>
  <a class="btn" href="<?= View::url(['p' => 'websites']) ?>">Manage websites</a></div>

<section class="kpis four">
  <div class="kpi"><span class="k-l"><span class="pulse"></span>Live now</span><span class="k-v"><?= View::num($tot['live']) ?></span><span class="sub">across <?= count($rows) ?> websites</span></div>
  <div class="kpi"><span class="k-l">Visitors today</span><span class="k-v"><?= View::num($tot['today']) ?></span></div>
  <div class="kpi"><span class="k-l">Visitors, 30 days</span><span class="k-v"><?= View::num($tot['v30']) ?></span><?= View::change($tot['v30'], $tot['p30']) ?></div>
  <div class="kpi"><span class="k-l">Pageviews, 30 days</span><span class="k-v"><?= View::num($tot['pv30']) ?></span><?= View::change($tot['pv30'], $tot['ppv30']) ?></div>
</section>

<section class="card">
  <div class="tbl-wrap"><table class="tbl big sites-tbl">
    <thead><tr><th>Website</th><th>Last 30 days</th><th class="r">Live</th><th class="r">Today</th><th class="r">7 days</th><th class="r">30 days</th><th class="r">Pageviews</th><th>Top source</th><th class="r">Goals</th><?php if (has_premium()): ?><th class="r">Google clicks</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $s = $r['site']; ?>
      <tr>
        <td><a class="site-link" href="<?= View::url(['p' => 'overview', 'site' => $s['id']]) ?>"><?= View::siteIcon($s, 20) ?><strong><?= h($s['name']) ?></strong></a><br>
          <span class="sub mono"><?= h($s['domain']) ?></span>
          <?php if (!$s['last_event_at']): ?><br><span class="status wait">waiting for first hit</span>
          <?php elseif (time() - (int)$s['last_event_at'] > 86400): ?><br><span class="status warn">no data for <?= h(View::ago((int)$s['last_event_at'])) ?></span><?php endif; ?></td>
        <td class="spark-cell"><a href="<?= View::url(['p' => 'overview', 'site' => $s['id'], 'range' => '30d']) ?>" aria-label="<?= h($s['name']) ?>: visitors over the last 30 days"><?= View::sparkline($r['spark']) ?></a></td>
        <td class="r num"><?= $r['live'] ? '<span class="live-n">' . (int)$r['live'] . '</span>' : '<span class="sub">0</span>' ?></td>
        <td class="r num"><?= View::num($r['today']) ?></td>
        <td class="r num"><?= View::num($r['v7']) ?></td>
        <td class="r num"><?= View::num($r['v30']) ?> <?= View::change($r['v30'], $r['p30']) ?></td>
        <td class="r num"><?= View::num($r['pv30']) ?></td>
        <td><?= $r['source'] ? h($r['source']) : '<span class="sub">—</span>' ?></td>
        <td class="r num"><?= $r['goals'] === null ? '<span class="sub">—</span>' : '<a href="' . h(View::url(['p' => 'report', 'r' => 'goals', 'site' => $s['id'], 'range' => '30d'])) . '">' . View::num($r['goals']) . '</a>' ?></td>
        <?php if (has_premium()): ?><td class="r num"><?= $r['gsc'] === null ? '<span class="sub">—</span>' : '<a href="' . h(View::url(['p' => 'report', 'r' => 'search', 'site' => $s['id'], 'range' => '30d'])) . '">' . View::num($r['gsc']) . '</a>' ?></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>
<p class="sub">Goals = conversions (visits that completed at least one goal).<?= has_premium() ? ' Google clicks need Search Console connected.' : '' ?></p>
