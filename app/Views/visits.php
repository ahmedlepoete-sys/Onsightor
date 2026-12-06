<?php
/** @var array $visits @var array $events @var int $total @var int $perPage @var int $pageNo @var array $site @var array $goalsAll @var array $vcounts */
require __DIR__ . '/_toolbar.php';
?>
<?php if (!$visits): ?>
  <section class="card pad"><p class="empty">No visits for this period<?= $filters ? ' with these filters' : '' ?>.</p></section>
<?php else: ?>
  <?php $recMap = Recordings::mapForSessions(array_column($visits, 'session_id'));
        $recMapPast = Recordings::mapForSessions(array_merge([], ...array_map(fn($l) => array_column($l, 'session_id'), array_values($past ?? [])))); ?>
  <?php foreach ($visits as $v) { $evs = $events[$v['session_id']] ?? []; require __DIR__ . '/_visit.php'; } ?>
  <div class="pager card">
    <span class="sub"><?= number_format(($pageNo - 1) * $perPage + 1) ?>–<?= number_format(min($total, $pageNo * $perPage)) ?> of <?= number_format($total) ?> visitors</span>
    <span class="pager-nav">
      <?php if ($pageNo > 1): ?><a class="btn sm" href="<?= h(View::here(['pg' => $pageNo - 1])) ?>">‹ Newer</a><?php endif; ?>
      <?php if ($pageNo * $perPage < $total): ?><a class="btn sm" href="<?= h(View::here(['pg' => $pageNo + 1])) ?>">Older ›</a><?php endif; ?>
    </span>
    <form method="get" action="index.php" class="inline">
      <?php foreach (View::$ctx as $k => $val): if ($k === 'f' || $k === 'n' || $k === 'pg' || $val === null || $val === '') continue; ?><input type="hidden" name="<?= h($k) ?>" value="<?= h((string)$val) ?>"><?php endforeach; ?>
      <?= View::filterInputs() ?>
      <select name="n" data-autosubmit aria-label="Visits per page"><?php foreach ([25, 50, 100, 250, 500] as $nn): ?><option <?= $nn === $perPage ? 'selected' : '' ?>><?= $nn ?></option><?php endforeach; ?></select>
    </form>
  </div>
<?php endif; ?>
