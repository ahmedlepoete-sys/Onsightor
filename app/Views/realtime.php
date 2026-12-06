<?php /** @var array $rt @var array $site */ ?>
<div class="top">
  <div><h1>Real-time</h1><span class="sub"><?= h($site['name']) ?> · updates every 10 seconds</span></div>
</div>
<div id="rt" data-src="<?= h(View::url(['p' => 'realtime_json', 'site' => $site['id']])) ?>">
  <section class="kpis rt-kpis">
    <div class="kpi big"><span class="k-l"><span class="pulse"></span>Active visitors</span><span class="k-v" data-rt="active"><?= (int)$rt['active'] ?></span><span class="sub">activity in the last 5 minutes</span></div>
    <div class="kpi"><span class="k-l">Pageviews, last 30 min</span><span class="k-v" data-rt="pageviews_30m"><?= (int)$rt['pageviews_30m'] ?></span>
      <div class="spark" data-rt="per_minute"></div></div>
  </section>
  <div class="grid three">
    <section class="card list"><header><h3>Pages being viewed</h3><div class="cols"><span>Visitors</span></div></header><div data-rt="pages"></div></section>
    <section class="card list"><header><h3>Sources</h3><div class="cols"><span>Visitors</span></div></header><div data-rt="sources"></div></section>
    <section class="card list"><header><h3>Countries</h3><div class="cols"><span>Visitors</span></div></header><div data-rt="countries"></div></section>
  </div>
  <section class="card list wide">
    <header><h3>Recent activity (30 min)</h3></header>
    <div data-rt="recent"></div>
  </section>
</div>
<script type="application/json" id="rt-initial"><?= json_encode($rt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
