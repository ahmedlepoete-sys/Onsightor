<?php /** @var array $noteList  notes in the visible period @var array $site */ $noteList = $noteList ?? []; ?>
<?php if (is_demo()): ?>
<?php if ($noteList): ?><div class="notes-bar"><?php foreach ($noteList as $n): ?><span class="note-chip"><span><?= h(date('j M', strtotime($n['day']))) ?> · <?= h($n['text']) ?></span></span><?php endforeach; ?></div><?php endif; ?>
<?php return; endif; ?>
<div class="notes-bar">
  <?php foreach ($noteList as $n): ?>
    <form method="post" action="index.php?p=note" class="note-chip" title="<?= h($n['website_id'] === null ? 'Shown on all websites' : 'This website') ?>">
      <?= Auth::csrfField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
      <input type="hidden" name="back" value="<?= h(View::here()) ?>">
      <span><?= h(date('j M', strtotime($n['day']))) ?> · <?= $n['website_id'] === null ? '★ ' : '' ?><?= h($n['text']) ?></span>
      <button type="submit" title="Delete note" data-confirm-btn>×</button>
    </form>
  <?php endforeach; ?>
  <button class="linkbtn" data-toggle-el="noteForm">+ Add note</button>
</div>
<form method="post" action="index.php?p=note" class="note-form" id="noteForm" hidden>
  <?= Auth::csrfField() ?><input type="hidden" name="action" value="add"><input type="hidden" name="site" value="<?= (int)$site['id'] ?>">
  <input type="hidden" name="back" value="<?= h(View::here()) ?>">
  <input type="date" name="day" value="<?= h((new DateTimeImmutable('now', new DateTimeZone($site['timezone'])))->format('Y-m-d')) ?>" required aria-label="Date">
  <input name="text" maxlength="140" placeholder="e.g. New homepage design, published 10 articles, Google update…" required aria-label="Note">
  <label class="sub"><input type="checkbox" name="all" value="1"> all websites</label>
  <button class="btn sm primary" type="submit">Save note</button>
</form>
