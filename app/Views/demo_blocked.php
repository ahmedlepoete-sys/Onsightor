<?php /** Shown when someone tries to change something in the public demo. */ ?>
<section class="card pad demo-blocked">
  <h1>Changes are switched off in the demo</h1>
  <p>This is a live demo of <?= h(app_name()) ?> with made-up data, so nothing here can be saved, added or deleted. Every report, filter and date range works.</p>
  <p><a class="btn primary" href="index.php">Back to the demo</a> <a class="btn" href="<?= h((string)config('demo_cta_url', '/')) ?>"><?= h((string)config('demo_cta_text', 'Get ' . app_name())) ?></a></p>
</section>
