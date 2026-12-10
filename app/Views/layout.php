<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<?php if (demo_indexable()): ?>
<meta name="robots" content="index, follow">
<meta name="description" content="Try Onsightor's live demo: self-hosted, cookie-free website analytics with visits, sources including AI assistants, pages, countries, goals and live visitors. Made-up data, nothing to install.">
<link rel="canonical" href="<?= h(rtrim((string)config('app_url', ''), '/') . '/') ?>">
<title>Live demo · Onsightor website analytics</title>
<?php else: ?>
<meta name="robots" content="noindex, nofollow, noarchive, nosnippet, noimageindex">
<title><?= h($title ?? app_name()) ?> · <?= h(app_name()) ?></title>
<?php endif; ?>
<link rel="stylesheet" href="assets/style.css?v=<?= APP_VERSION ?>">
<?php if (!empty($player)): ?><link rel="stylesheet" href="assets/replay.css?v=<?= APP_VERSION ?>"><?php endif; ?>
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3E%3Crect width='16' height='16' rx='4' fill='%232E3AC2'/%3E%3Cpath d='M4 11V8M8 11V5M12 11V7' stroke='white' stroke-width='2' stroke-linecap='round'/%3E%3C/svg%3E">
</head>
<?php $flash = View::flash(); ?>
<?php if (!empty($bare)): ?>
<body class="bare">
<main class="bare-main"><?= $content ?></main>
</body>
<?php else: ?>
<body>
<?php
  $short = ['pages' => 'Pages', 'sources' => 'Sources', 'campaigns' => 'Campaigns', 'locations' => 'Places', 'devices' => 'Devices', 'events' => 'Events', 'goals' => 'Goals', 'search' => 'Keywords'];
  $keep = isset($range) ? $range->query() + ['f' => $filters ?? []] : [];
  $isManage = in_array($page, ['websites', 'website', 'settings', 'backups', 'security', 'updates'], true);
?>
<?php if (is_demo()): ?>
<div class="demo-bar" role="note">
  <span><strong>Live demo</strong> with made-up data. Look around freely: changes are switched off.</span>
  <a href="<?= h((string)config('demo_cta_url', '/')) ?>"><?= h((string)config('demo_cta_text', 'Get ' . app_name())) ?></a>
</div>
<?php endif; ?>
<header class="mast">
  <div class="mast-row">
    <a class="mark" href="<?= View::url(['p' => count($sites ?? []) > 1 ? 'sites' : 'overview']) ?>" aria-label="<?= h(app_name()) ?> home"><span class="logo" aria-hidden="true"></span></a>
    <?php if (!empty($sites) && $site): ?>
    <?php
      $swQ = ['p' => str_starts_with($page, 'report:') ? 'report' : (in_array($page, ['overview', 'realtime', 'visits'], true) ? $page : 'overview')];
      if (str_starts_with($page, 'report:')) $swQ['r'] = substr($page, 7);
      if (isset($range)) $swQ += $range->query();
    ?>
    <details class="switch pop" data-switch>
      <summary aria-label="Website: <?= h($site['name']) ?>. Change website">
        <?= View::siteIcon($site, 26) ?><span class="sw-name"><?= h($site['name']) ?></span><span class="sw-chev" aria-hidden="true"></span>
      </summary>
      <ul class="sw-list" aria-label="Websites">
        <?php foreach ($sites as $s): $cur = (int)$s['id'] === (int)$site['id']; ?>
          <li><a href="<?= h(View::url(['site' => (int)$s['id']] + $swQ)) ?>" class="<?= $cur ? 'on' : '' ?>" <?= $cur ? 'aria-current="true"' : '' ?>>
            <?= View::siteIcon($s, 18) ?><span class="sw-txt"><span class="sw-n"><?= h($s['name']) ?></span><span class="sw-d"><?= h($s['domain']) ?></span></span>
          </a></li>
        <?php endforeach; ?>
        <?php if (count($sites) > 1): ?><li class="sw-all"><a href="<?= h(View::url(['p' => 'sites'])) ?>">All websites</a></li><?php endif; ?>
      </ul>
    </details>
    <?php else: ?><span class="sw-name solo"><?= h(app_name()) ?></span><?php endif; ?>
    <nav class="mast-tools" aria-label="Account">
      <?php if (count($sites ?? []) > 1): ?><a href="<?= View::url(['p' => 'sites']) ?>" class="<?= $page === 'sites' ? 'on' : '' ?>" <?= $page === 'sites' ? 'aria-current="page"' : '' ?>>All websites</a><?php endif; ?>
      <?php if (is_demo()): ?>
      <a class="demo-cta" href="<?= h((string)config('demo_cta_url', '/')) ?>"><?= h((string)config('demo_cta_text', 'Get ' . app_name())) ?></a>
      <?php else: ?>
      <?php $upd = UpdateCheck::available(); $notes = Announcements::current(); $unreadN = count(array_filter($notes, fn($a) => $a['unread']));
      if ($upd || $notes): $back = 'index.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''); ?>
      <details class="more pop bell-pop"<?= $unreadN ? ' data-unread="1"' : '' ?>>
        <summary class="bell" aria-label="Notifications<?= $upd || $unreadN ? ' (new)' : '' ?>" title="Notifications">
          <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20.5a2 2 0 0 0 4 0"/></svg><?php if ($upd || $unreadN): ?><span class="bell-dot"></span><?php endif; ?></summary>
        <div class="more-list notif-list">
          <?php if ($upd): ?>
          <a class="notif notif-update" href="<?= View::url(['p' => 'updates']) ?>"><span><span class="notif-kind">Update</span><strong>Onsightor <?= h($upd['version']) ?> is available</strong><span class="notif-body">Install it in one click on the Updates page.</span></span></a>
          <?php endif; ?>
          <?php foreach ($notes as $a): ?>
          <div class="notif notif-<?= h($a['kind']) ?><?= $a['unread'] ? ' is-unread' : '' ?>">
            <span class="notif-kind"><?= h(Announcements::KINDS[$a['kind']]) ?><?= $a['date'] !== '' ? ' · ' . h(date('j M Y', (int)strtotime($a['date']))) : '' ?></span>
            <strong><?= h($a['title']) ?></strong>
            <?php if ($a['body'] !== ''): ?><span class="notif-body"><?= nl2br(h($a['body'])) ?></span><?php endif; ?>
            <span class="notif-acts">
              <?php if ($a['link'] !== ''): ?><a href="<?= h($a['link']) ?>" target="_blank" rel="noopener noreferrer">Read more</a><?php endif; ?>
              <form method="post" action="index.php?p=notices"><?= Auth::csrfField() ?><input type="hidden" name="action" value="dismiss"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><input type="hidden" name="back" value="<?= h($back) ?>"><button type="submit">Dismiss</button></form>
            </span>
          </div>
          <?php endforeach; ?>
          <?php if ($unreadN): ?>
          <form method="post" action="index.php?p=notices" class="notif-read"><?= Auth::csrfField() ?><input type="hidden" name="action" value="read"><input type="hidden" name="back" value="<?= h($back) ?>"><button type="submit">Mark all as read</button></form>
          <?php endif; ?>
        </div>
      </details>
      <?php endif; ?>
      <details class="more pop">
        <summary class="<?= $isManage ? 'on' : '' ?>">Manage</summary>
        <div class="more-list">
          <a href="<?= View::url(['p' => 'websites']) ?>" <?= in_array($page, ['websites', 'website'], true) ? 'aria-current="page"' : '' ?>>Websites &amp; tracking code</a>
          <a href="<?= View::url(['p' => 'settings']) ?>" <?= $page === 'settings' ? 'aria-current="page"' : '' ?>>Settings</a>
          <a href="<?= View::url(['p' => 'backups']) ?>" <?= $page === 'backups' ? 'aria-current="page"' : '' ?>>Backups</a>
          <a href="<?= View::url(['p' => 'security']) ?>" <?= $page === 'security' ? 'aria-current="page"' : '' ?>>Security</a>
          <a href="<?= View::url(['p' => 'updates']) ?>" <?= $page === 'updates' ? 'aria-current="page"' : '' ?>>Updates <span class="ver">v<?= APP_VERSION ?></span></a>
          <?php if (edition() !== 'full'): ?><a href="https://onsightor.com/docs" target="_blank" rel="noopener" title="No support is offered: the guides are the only help">Guides (the only help)</a><?php endif; ?>
          <form method="post" action="index.php?p=logout"><?= Auth::csrfField() ?><button type="submit">Sign out</button></form>
        </div>
      </details>
      <?php endif; ?>
    </nav>
  </div>
  <?php if (!empty($sites) && $site): ?>
  <nav class="sections" aria-label="Reports">
    <a href="<?= h(View::url(['p' => 'overview'] + $keep)) ?>" class="<?= $page === 'overview' ? 'on' : '' ?>" <?= $page === 'overview' ? 'aria-current="page"' : '' ?>>Overview</a>
    <a href="<?= View::url(['p' => 'realtime']) ?>" class="<?= $page === 'realtime' ? 'on' : '' ?>" <?= $page === 'realtime' ? 'aria-current="page"' : '' ?>>Live</a>
    <a href="<?= h(View::url(['p' => 'visits'] + $keep)) ?>" class="<?= in_array($page, ['visits', 'visitor'], true) ? 'on' : '' ?>" <?= $page === 'visits' ? 'aria-current="page"' : '' ?>>Visits</a>
    <span class="sec-gap" aria-hidden="true"></span>
    <?php if (defined('REPORTS')) foreach (REPORTS as $rk => [$rl]): $on = $page === 'report:' . $rk; ?>
      <a href="<?= h(View::url(['p' => 'report', 'r' => $rk] + $keep)) ?>" class="<?= $on ? 'on' : '' ?>" <?= $on ? 'aria-current="page"' : '' ?>><?= h($short[$rk] ?? $rl) ?></a>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>
</header>
<main class="main" id="main">
  <?php if ($flash): ?><div class="flash <?= h($flash[0]) ?>"><?= h($flash[1]) ?></div><?php endif; ?>
  <?= $content ?>
  <?php if (in_array($page ?? '', ['overview', 'realtime', 'report:locations'], true)) echo Geo::credit(); ?>
</main>
<div class="tip" id="tip" hidden></div>
<?php if (!empty($player)): ?><script src="assets/replay.js?v=<?= APP_VERSION ?>"></script><script src="assets/player.js?v=<?= APP_VERSION ?>"></script><?php endif; ?>
<script src="assets/app.js?v=<?= APP_VERSION ?>"></script>
</body>
<?php endif; ?>
</html>
