<?php
/** One visit card. @var array $v session row @var array $evs its events @var array $site @var array $goalsAll @var array $vcounts @var bool $inProfile */
$tzV = new DateTimeZone($site['timezone']);
$start = (new DateTimeImmutable('@' . $v['started_at']))->setTimezone($tzV);
$firstPv = null; foreach ($evs as $e) { if ($e['name'] === 'pageview') { $firstPv = $e; break; } }
$city = $firstPv['city'] ?? ($evs[0]['city'] ?? null);
$os = $firstPv['os'] ?? ($evs[0]['os'] ?? null);
$screen = $firstPv['screen_w'] ?? null;
$actions = count($evs);
$hit = [];
foreach ($goalsAll as $g) foreach ($evs as $e) if (Goals::matches($g, $e)) { $hit[] = $g['name']; break; }
// Group consecutive reloads of the same page
$items = [];
foreach ($evs as $e) {
    $last = $items ? $items[count($items) - 1] : null;
    if ($e['name'] === 'pageview' && $last && $last['e']['name'] === 'pageview' && $last['e']['path'] === $e['path']) {
        $items[count($items) - 1]['n']++; $items[count($items) - 1]['time'] += (int)$e['engaged']; continue;
    }
    $items[] = ['e' => $e, 'n' => 1, 'time' => (int)$e['engaged']];
}
$host = $firstPv['hostname'] ?? $site['domain'];
$safeLink = function (string $url): string {   // only real web addresses become links (never javascript:, data:, …)
    return preg_match('~^https?://~i', $url)
        ? '<a class="a-url" dir="ltr" href="' . h($url) . '" target="_blank" rel="noopener noreferrer">' . h($url) . '</a>'
        : '<span class="a-url mono">' . h($url) . '</span>';
};
?>
<article class="visit">
  <div class="v-meta">
    <div class="v-when"><?= h($start->format('l, F j, Y - H:i:s')) ?></div>
    <div class="v-loc"><?= View::flag($v['country']) ?> <?= h($city ?: View::country($v['country'])) ?><?= $city && $v['country'] ? '<span class="sub">, ' . h(View::country($v['country'])) . '</span>' : '' ?></div>
    <div class="v-src"><?= View::sourceLine($v) ?></div>
    <div class="v-dev"><?= View::deviceIcon($v['device']) ?> <?= View::uaLine($v['browser'] ?? null, $os ?? null) ?><?= $screen ? '<span class="sub"> · ' . (int)$screen . 'px</span>' : '' ?></div>
    <?php if (!empty($recMap[$v['session_id']])): ?><a class="v-rec" href="<?= h(View::url(['p' => 'recording', 'id' => (int)$recMap[$v['session_id']]])) ?>"><span class="v-rec-ico" aria-hidden="true"></span>Watch recording</a><?php endif; ?>
    <?php if ($hit): ?><div class="v-goals"><?php foreach ($hit as $gn): ?><span class="tag goal">🎯 <?= h($gn) ?></span> <?php endforeach; ?></div><?php endif; ?>
  </div>
  <div class="v-actions">
    <div class="v-sum"><?= $actions ?> action<?= $actions === 1 ? '' : 's' ?><?= $v['duration'] ? ' · ' . h(View::duration((int)$v['duration'])) : '' ?>
      <?php if (empty($inProfile) && ($vcounts[$v['visitor_id']] ?? 1) > 1): ?>
        <a class="v-prof" href="<?= h(View::url(['p' => 'visitor', 'site' => $site['id'], 'vid' => $v['visitor_id']])) ?>">Visitor profile (<?= (int)$vcounts[$v['visitor_id']] ?> visits)</a>
      <?php endif; ?></div>
    <ol class="v-list">
      <?php $num = 0; foreach ($items as $it): $num++; $e = $it['e']; $props = json_decode((string)($e['props'] ?? ''), true) ?: []; $time = date('H:i:s', (int)$e['ts']); ?>
        <?php if ($e['name'] === 'pageview'): ?>
          <li class="a-pv" title="<?= h((new DateTimeImmutable('@' . $e['ts']))->setTimezone($tzV)->format('M j, Y H:i:s')) ?> — time on page: <?= h(View::duration($it['time'])) ?><?= $e['scroll'] ? ', scrolled ' . (int)$e['scroll'] . '%' : '' ?>">
            <span class="a-num"><?= $num ?></span>
            <div><span class="a-title" dir="auto"><?= $it['n'] > 1 ? '<span class="reload">↻' . $it['n'] . '</span> ' : '' ?><?= h($e['title'] ?: '(no title)') ?></span>
              <bdi><a class="a-url" dir="ltr" href="<?= h('https://' . ($e['hostname'] ?: $host) . $e['path']) ?>" target="_blank" rel="noopener noreferrer"><?= h($e['path']) ?></a></bdi>
              <span class="a-time"><?= $it['time'] ? h(View::duration($it['time'])) : '' ?></span></div></li>
        <?php elseif ($e['name'] === 'File Download'): ?>
          <li class="a-ev"><span class="a-num"><?= $num ?></span><div><span class="a-ico" aria-hidden="true">⤓</span> Download · <?= $safeLink((string)($props['url'] ?? '')) ?></div></li>
        <?php elseif ($e['name'] === 'Outbound Link'): ?>
          <li class="a-ev"><span class="a-num"><?= $num ?></span><div><span class="a-ico" aria-hidden="true">↗</span> Outbound link · <?= $safeLink((string)($props['url'] ?? '')) ?></div></li>
        <?php elseif ($e['name'] === '404'): ?>
          <li class="a-ev bad"><span class="a-num"><?= $num ?></span><div><span class="a-ico" aria-hidden="true">⚠</span> Page not found · <span class="mono"><?= h((string)($props['path'] ?? $e['path'])) ?></span></div></li>
        <?php else: ?>
          <li class="a-ev"><span class="a-num"><?= $num ?></span><div><span class="a-ico" aria-hidden="true">⚡</span> Event <b><?= h($e['name']) ?></b><?php if ($props): ?> <span class="sub"><?= h(implode(', ', array_map(fn($k, $val) => $k . ' = ' . (is_scalar($val) ? (string)$val : json_encode($val)), array_keys($props), $props))) ?></span><?php endif; ?></div></li>
        <?php endif; ?>
      <?php endforeach; ?>
    </ol>
  </div>
  <?php $pv = empty($inProfile) ? ($past[$v['visitor_id']] ?? []) : []; if ($pv): $nAll = (int)($vcounts[$v['visitor_id']] ?? count($pv) + 1); ?>
    <details class="v-past">
      <summary><span class="v-past-n"><?= $nAll - 1 ?> earlier visit<?= $nAll - 1 === 1 ? '' : 's' ?></span>
        <span class="sub">· first seen <?= h((new DateTimeImmutable('@' . end($pv)['started_at']))->setTimezone($tzV)->format('j M Y')) ?></span></summary>
      <ol class="v-past-list">
        <?php foreach ($pv as $ps): ?>
          <li>
            <span class="v-past-when"><?= h((new DateTimeImmutable('@' . $ps['started_at']))->setTimezone($tzV)->format('D j M Y, H:i')) ?></span>
            <span class="v-past-src"><?= View::sourceLine($ps) ?></span>
            <span class="sub"><?= (int)$ps['pageviews'] ?> page<?= (int)$ps['pageviews'] === 1 ? '' : 's' ?><?= $ps['duration'] ? ' · ' . h(View::duration((int)$ps['duration'])) : '' ?> · <?= h($ps['entry_path'] ? rawurldecode((string)$ps['entry_path']) : '') ?></span>
            <?php if (!empty($recMapPast[$ps['session_id']])): ?><a class="v-past-rec" href="<?= h(View::url(['p' => 'recording', 'id' => (int)$recMapPast[$ps['session_id']]])) ?>">Watch</a><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ol>
      <?php if ($nAll - 1 > count($pv)): ?><p class="sub">Showing the latest <?= count($pv) ?>.</p><?php endif; ?>
      <a class="v-prof" href="<?= h(View::url(['p' => 'visitor', 'site' => $site['id'], 'vid' => $v['visitor_id']])) ?>">Open full visitor profile</a>
    </details>
  <?php endif; ?>
</article>
