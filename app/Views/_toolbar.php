<?php
/** @var array $site @var Range $range @var int $live @var string $heading @var array $filters */
$q = $range->query();
?>
<div class="top">
  <div>
    <h1><?= h($heading) ?></h1>
    <a class="live" href="<?= View::url(['p' => 'realtime']) ?>"><span class="pulse"></span><?= (int)$live ?> live now</a>
  </div>
  <form method="get" action="index.php" class="range">
    <?php foreach (['p', 'site', 'r', 'tab'] as $k): if (!empty(View::$ctx[$k])): ?>
      <input type="hidden" name="<?= $k ?>" value="<?= h((string)View::$ctx[$k]) ?>">
    <?php endif; endforeach; ?>
    <?= View::filterInputs() ?>
    <select name="range" data-range aria-label="Date range">
      <?php foreach (Range::PRESETS as $k => $label): ?>
        <option value="<?= h($k) ?>" <?= $range->key === $k ? 'selected' : '' ?>><?= h($label) ?></option>
      <?php endforeach; ?>
    </select>
    <span class="custom" <?= $range->key === 'custom' ? '' : 'hidden' ?>>
      <input type="date" name="from" value="<?= h($q['from'] ?? '') ?>" aria-label="From">
      <input type="date" name="to" value="<?= h($q['to'] ?? '') ?>" aria-label="To">
      <button class="btn" type="submit">Apply</button>
    </span>
  </form>
</div>
<?php if ($filters): ?>
<div class="chips">
  <span class="sub">Filtered by</span>
  <?php foreach ($filters as $k => $v): ?>
    <a class="chip<?= (View::$ctx['r'] ?? '') === 'search' ? ' filt' : '' ?>" href="<?= h(View::removeFilter($k)) ?>" title="Remove this filter">
      <b><?= h(Stats::FILTERS[$k]) ?></b> is <?= View::filterLabel($k, $v) ?> <span class="x">×</span></a>
  <?php endforeach; ?>
  <?php if (count($filters) > 1): ?><a class="sub clear" href="<?= h(View::here(['f' => null])) ?>">Clear all</a><?php endif; ?>
</div>
<?php endif; ?>
