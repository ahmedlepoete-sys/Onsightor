<?php
/** Same-day visitor profile. @var array $sessions @var array $events @var array $site @var array $goalsAll */
$tzV = new DateTimeZone($site['timezone']);
$first = end($sessions); $last = reset($sessions);
$pv = 0; $ev = 0; $time = 0; $conv = [];
foreach ($sessions as $s) { $pv += (int)$s['pageviews']; $ev += (int)$s['events']; $time += (int)$s['duration']; }
foreach ($events as $list) foreach ($list as $e) foreach ($goalsAll as $g) if (Goals::matches($g, $e)) $conv[$g['id']] = $g['name'];
$anyEv = null; foreach ($events as $list) { foreach ($list as $e) { if ($e['name'] === 'pageview') { $anyEv = $e; break 2; } } }
?>
<div class="top"><div><h1>Visitor profile</h1><span class="sub">Every visit from this browser — recognised for up to 13 months with an anonymous ID kept only on your site.</span></div>
  <a class="btn" href="<?= h(View::url(['p' => 'visits', 'site' => $site['id']])) ?>">← Visits log</a></div>
<section class="card pad profile">
  <div class="p-grid">
    <div><span class="k-l">Location</span><div><?= View::flag($last['country']) ?> <?= h(($anyEv['city'] ?? '') ?: View::country($last['country'])) ?></div></div>
    <div><span class="k-l">Device</span><div><?= View::deviceIcon($last['device']) ?> <?= h(ucfirst((string)$last['device'])) ?> · <?= View::uaLine($last['browser'] ?? null, $anyEv['os'] ?? null) ?><?= !empty($anyEv['screen_w']) ? ' · ' . (int)$anyEv['screen_w'] . 'px' : '' ?></div></div>
    <div><span class="k-l">First visit</span><div><?= h((new DateTimeImmutable('@' . $first['started_at']))->setTimezone($tzV)->format('D j M, H:i')) ?> — <?= View::sourceLine($first) ?></div></div>
    <div><span class="k-l">Last visit</span><div><?= h((new DateTimeImmutable('@' . $last['started_at']))->setTimezone($tzV)->format('D j M, H:i')) ?> — <?= View::sourceLine($last) ?></div></div>
  </div>
  <p>Spent a total of <b><?= h(View::duration($time)) ?></b> on the website and performed <b><?= $pv + $ev ?> actions</b> (<?= $pv ?> pageviews, <?= $ev ?> events) in <b><?= count($sessions) ?> visit<?= count($sessions) === 1 ? '' : 's' ?></b>.
    <?= $conv ? 'Converted <b>' . count($conv) . '</b> goal' . (count($conv) === 1 ? '' : 's') . ': ' . h(implode(', ', $conv)) . '.' : 'Converted no goals.' ?></p>
</section>
<?php $recMap = Recordings::mapForSessions(array_column($sessions, 'session_id')); ?>
<?php $i = count($sessions); foreach ($sessions as $v) { $evs = $events[$v['session_id']] ?? []; $inProfile = true; echo '<h2 class="section-h">Visit #' . $i-- . '</h2>'; require __DIR__ . '/_visit.php'; } ?>
