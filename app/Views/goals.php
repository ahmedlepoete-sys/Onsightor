<?php
/**
 * @var array $site @var Range $range @var Stats $st @var array $filters @var array $goals @var ?array $goal
 * @var array $summaries goal id => [cur, prev] @var array $gseries @var array $evNames @var array $pagePaths
 */
$f = $range->from; $t = $range->to;
require __DIR__ . '/_toolbar.php';
?>
<section class="card">
  <header class="card-h"><h3>Goals</h3><?php if (!is_demo()): ?><button class="btn sm" data-toggle-el="goalForm">+ New goal</button><?php endif; ?></header>
  <?php if (!is_demo()): ?><form method="post" action="<?= h(View::here()) ?>" class="form pad" id="goalForm" <?= $goals ? 'hidden' : '' ?>>
    <?= Auth::csrfField() ?><input type="hidden" name="action" value="goal_add">
    <div class="row">
      <label>Name<input name="name" maxlength="80" placeholder="Newsletter signup" required></label>
      <label>Completed when
        <select name="type" data-goal-type><option value="event">an event happens</option><option value="page">a page is visited</option></select></label>
      <label>Event name / page path<input name="match" id="goalMatch" maxlength="300" required list="evNames"></label>
    </div>
    <div class="row" data-goal-ev>
      <label>Only when property (optional)<input name="prop_key" maxlength="40" placeholder="plan"></label>
      <label>equals<input name="prop_value" maxlength="200" placeholder="pro"></label>
    </div>
    <datalist id="evNames"><?php foreach ($evNames as $n): ?><option value="<?= h($n) ?>"><?php endforeach; ?></datalist>
    <datalist id="pagePaths"><?php foreach ($pagePaths as $n): ?><option value="<?= h($n) ?>"><?php endforeach; ?></datalist>
    <p class="sub">Page paths: <code>/thank-you</code> exact, <code>/blog/*</code> any page under /blog/. Goals use data already collected, so they show past conversions too.</p>
    <button class="btn primary" type="submit">Create goal</button>
  </form><?php endif; ?>
  <?php if (!$goals): ?>
    <p class="empty pad">No goals yet. Examples: event <code>newsletter_subscribed</code>, event <code>File Download</code>, page <code>/thank-you</code>.</p>
  <?php else: ?>
  <div class="tbl-wrap"><table class="tbl big">
    <thead><tr><th>Goal</th><th class="r">Conversions</th><th class="r">Conv. rate</th><th class="r">Completions</th><th class="r">Visitors</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($goals as $g): [$cur, $prev] = $summaries[$g['id']]; $on = $goal && (int)$goal['id'] === (int)$g['id']; ?>
      <tr class="<?= $on ? 'sel' : '' ?>">
        <td><a href="<?= h(View::here(['goal' => $g['id']])) ?>"><strong><?= h($g['name']) ?></strong></a><br><span class="sub"><?= h(Goals::describe($g)) ?></span></td>
        <td class="r num"><?= View::num($cur['conversions']) ?> <?= View::change($cur['conversions'], $prev['conversions']) ?></td>
        <td class="r num"><?= number_format($cur['rate'], $cur['rate'] < 10 ? 2 : 1) ?>% <?= View::change($cur['rate'], $prev['rate']) ?></td>
        <td class="r num"><?= View::num($cur['completions']) ?></td>
        <td class="r num"><?= View::num($cur['visitors']) ?></td>
        <td class="r">
          <a class="btn sm" href="<?= h(View::addFilter('goal', (string)$g['id'], ['p' => 'overview', 'r' => null, 'tab' => null, 'goal' => null])) ?>" title="Show the whole dashboard for visits that converted">Filter dashboard</a>
<?php if (!is_demo()): ?>          <form method="post" action="<?= h(View::here()) ?>" class="inline" data-confirm="Delete the goal “<?= h($g['name']) ?>”? Collected events are kept."><?= Auth::csrfField() ?>
            <input type="hidden" name="action" value="goal_delete"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><button class="btn sm" type="submit" title="Delete goal">✕</button></form><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <p class="sub pad">Conversion rate = visits with at least one completion ÷ all visits (with the active filters).</p>
  <?php endif; ?>
</section>

<?php if ($goal): [$cur, $prev] = $summaries[$goal['id']]; ?>
<h2 class="section-h">🎯 <?= h($goal['name']) ?></h2>
<section class="kpis four compact" aria-label="Key figures" tabindex="0">
  <div class="kpi"><span class="k-l">Conversions</span><span class="k-v"><?= View::num($cur['conversions']) ?></span><?= View::change($cur['conversions'], $prev['conversions']) ?></div>
  <div class="kpi"><span class="k-l">Conversion rate</span><span class="k-v"><?= number_format($cur['rate'], 2) ?>%</span><?= View::change($cur['rate'], $prev['rate']) ?></div>
  <div class="kpi"><span class="k-l">Completions</span><span class="k-v"><?= View::num($cur['completions']) ?></span><?= View::change($cur['completions'], $prev['completions']) ?></div>
  <div class="kpi"><span class="k-l">Converting visitors</span><span class="k-v"><?= View::num($cur['visitors']) ?></span><?= View::change($cur['visitors'], $prev['visitors']) ?></div>
</section>
<section class="card chart-card">
  <div class="legend"><span class="sw vi"></span>Conversions <span class="sw pv"></span>Visits</div>
  <?= View::chart($gseries, ['Conversions', 'Visits'], $chartNotes ?? []) ?>
</section>
<?php
$gcols = ['conversions' => 'Conv.', 'sessions' => 'Visits', 'rate' => 'Rate'];
$withRate = function (array $rows) { foreach ($rows as &$r) $r['rate'] = $r['sessions'] ? round($r['conversions'] / $r['sessions'] * 100, 1) : 0; return $rows; };
$cardOpt = ['empty' => 'No conversions in this period.'];
?>
<div class="grid">
  <?= View::card('Converting channels', 'channels', $withRate($st->goalBreakdown($goal, 'channels', $f, $t)), $gcols, $cardOpt) ?>
  <?= View::card('Converting sources', 'sources', $withRate($st->goalBreakdown($goal, 'sources', $f, $t)), $gcols, $cardOpt) ?>
  <?= View::card('Converting landing pages', 'entry', $withRate($st->goalBreakdown($goal, 'entry', $f, $t)), $gcols, $cardOpt) ?>
  <?= View::card('Converting campaigns', 'campaigns', $withRate($st->goalBreakdown($goal, 'campaigns', $f, $t)), $gcols, $cardOpt) ?>
  <?= View::card('Converting countries', 'countries', $withRate($st->goalBreakdown($goal, 'countries', $f, $t)), $gcols, $cardOpt) ?>
  <?= View::card('AI assistants', 'ai', $withRate($st->goalBreakdown($goal, 'ai', $f, $t)), $gcols, ['empty' => 'No conversions from AI assistants in this period.']) ?>
</div>
<p class="sub">Rate = conversions ÷ visits from that source / page / country. Click a row to filter the whole report by it.</p>
<?php endif; ?>
