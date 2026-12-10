/*! Personal Analytics tracker — no cookies; one anonymous random ID in this site's own storage (13 months) to recognise returning visitors. */
(function (w, d) {
  'use strict';
  var sc = d.currentScript;
  // Speed tools (Cloudflare Rocket Loader, "combine JavaScript" options) can run this file without currentScript,
  // or inside a combined file whose tag has no data-site: then find our own tag on the page.
  if (!sc || !sc.getAttribute('data-site')) sc = d.querySelector('script[data-site][data-api],script[data-site][data-relay],script[data-site][src*="s.js"]');
  if (!sc) return;
  // One tracker per site and server: the same line twice on a page counts once, but two different dashboards
  // (another site ID or server) each get the visit. (Older trackers set __pa = 1.)
  var seen = w.__pa;
  if (!seen || typeof seen !== 'object') seen = w.__pa = {};
  var key = sc.getAttribute('data-site') + '|' + (sc.getAttribute('data-relay') || sc.getAttribute('data-api') || sc.src);
  if (seen[key]) return;
  seen[key] = 1;
  var site = sc.getAttribute('data-site');
  // data-relay: tracking from the site's own domain through a relay file (see "Track from your own domain").
  var relay = sc.getAttribute('data-relay');
  var rq = relay && relay.indexOf('?') >= 0 ? '&' : '?';
  var ep = relay ? relay + rq + 'e=c.php' : (sc.getAttribute('data-api') || sc.src.replace(/[^\/?#]*([?#].*)?$/, 'c.php'));
  var useScroll = sc.getAttribute('data-scroll') !== 'false';
  var useClicks = sc.getAttribute('data-clicks') !== 'false';
  var useHash = sc.getAttribute('data-hash') === 'true';
  var useRec = sc.getAttribute('data-rec') !== 'false';
  // data-api pins the server: cache plugins (e.g. WP Rocket) may copy s.js to the site's own domain,
  // so the script's own address can't be trusted to find c.php / r.php / rec.js.
  var base = (sc.getAttribute('data-api') || sc.src).replace(/[^\/?#]*([?#].*)?$/, '');
  var U = function (name, q) { return relay ? relay + rq + 'e=' + name + (q ? '&' + q : '') : base + name + (q ? '?' + q : ''); };
  var L = w.location, nav = w.navigator;
  var dlRe = /\.(pdf|zip|rar|7z|gz|tar|dmg|exe|msi|apk|docx?|xlsx?|pptx?|csv|txt|rtf|odt|ods|mp3|mp4|mov|avi|wav|epub|svg|png|jpe?g|webp|gif|psd|ai|eps|ttf|otf|woff2?|iso|json|xml)$/i;

  // Self-exclusion: open any page of your site once with ?pa_ignore=on (or =off to undo).
  // This is the only storage use and only happens on your own browser when you ask for it.
  var ignored = false;
  try {
    var m = L.search.match(/[?&]pa_ignore=(on|off)/);
    if (m) { m[1] === 'on' ? localStorage.setItem('pa_ignore', '1') : localStorage.removeItem('pa_ignore'); }
    ignored = localStorage.getItem('pa_ignore') === '1';
  } catch (e) {}
  var local = /^(localhost|127\.|\[::1\])/.test(L.hostname) && sc.getAttribute('data-local') !== 'true';
  if (!site || nav.webdriver || local || L.protocol === 'file:') ignored = true;

  function uid() {
    if (w.crypto && crypto.getRandomValues) {
      var a = new Uint8Array(12); crypto.getRandomValues(a);
      return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    }
    return (Date.now().toString(36) + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2)).slice(0, 24);
  }

  // Returning visitors: a random ID kept in this site's own storage for 13 months (never extended, never shared
  // with other sites, no personal data). data-visitor="off" disables it.
  var vid = null;
  if (!ignored && sc.getAttribute('data-visitor') !== 'off') {
    try {
      var vo = JSON.parse(localStorage.getItem('pa_vid') || 'null');
      if (!vo || !/^[a-f0-9]{24}$/.test(vo.id) || !(Date.now() - vo.t < 395 * 864e5)) {
        vo = { id: uid(), t: Date.now() };
        localStorage.setItem('pa_vid', JSON.stringify(vo));
      }
      vid = vo.id;
    } catch (e) {}
  }

  function send(o) {
    if (ignored) return;
    o.s = site;
    if (vid) o.v = vid;
    var b = JSON.stringify(o);
    if (b.length > 8000) return;
    try { if (nav.sendBeacon && nav.sendBeacon(ep, b)) return; } catch (e) {}
    try { fetch(ep, { method: 'POST', body: b, keepalive: true, mode: 'no-cors', credentials: 'omit' }); } catch (e) {}
  }

  // ---- pageviews + engagement ------------------------------------------------
  var cur = null, lastUrl = null, lastAt = 0, firstRef = d.referrer;

  function now() { return Date.now(); }
  function visible() { return d.visibilityState === 'visible'; }

  function flush() {
    if (!cur) return;
    if (cur.vs) { cur.eng += now() - cur.vs; cur.vs = visible() ? now() : 0; }
    var e = Math.round(cur.eng / 1000);
    if (e === cur.se && cur.sd === cur.ss) return;
    cur.se = e; cur.ss = cur.sd;
    send({ t: 'ping', pv: cur.id, e: e, sd: cur.sd });
  }

  function href() { return useHash ? L.href : L.href.split('#')[0]; }

  function pageview(force) {
    var u = href();
    if (!force && u === lastUrl && now() - lastAt < 1500) return; // de-duplicate rapid repeats
    flush();
    var ref = lastUrl || firstRef;
    lastUrl = u; lastAt = now();
    cur = { id: uid(), eng: 0, vs: visible() ? now() : 0, sd: 0, se: 0, ss: 0 };
    send({ t: 'pv', id: cur.id, u: u, r: ref, ti: d.title, w: w.screen ? screen.width : 0 });
    if (w.__paRecMark) w.__paRecMark(u);
    rec();
    if (useScroll) setTimeout(onScroll, 300);
  }

  // ---- session recording (only for visits the server picks; typing is masked in rec.js) ----
  var recCfg = null, recAsked = false, recStarted = false;
  function recMatch(path) {
    var p = recCfg.p || [];
    if (!p.length) return true;
    for (var i = 0; i < p.length; i++) {
      var re = new RegExp('^' + p[i].replace(/[.+?^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*') + '$');
      if (re.test(path)) return true;
    }
    return false;
  }
  function rec() {
    if (ignored || !useRec || recStarted || !w.fetch || !w.Promise) return;
    if (!recCfg) {
      if (recAsked) return;
      recAsked = true;
      fetch(U('r.php', 'c=' + encodeURIComponent(site) + (vid ? '&v=' + vid : '')), { credentials: 'omit' })
        .then(function (r) { return r.json(); }).then(function (c) { recCfg = c || { on: 0 }; rec(); }).catch(function () {});
      return;
    }
    if (!recCfg.on || !recMatch(L.pathname) || w.__paRec) return;   // one recording per page
    recStarted = true;
    w.__paRec = { site: site, vid: vid, ep: U('r.php'), max: recCfg.m || 600, pv: function () { return cur ? cur.id : null; } };
    var s2 = d.createElement('script');
    s2.src = U('rec.js', 'v=5'); s2.async = true;
    (d.head || d.documentElement).appendChild(s2);
  }

  d.addEventListener('visibilitychange', function () {
    if (!cur) return;
    if (visible()) { cur.vs = now(); } else { flush(); }
  });
  w.addEventListener('pagehide', flush);

  // ---- scroll depth (sent with the engagement ping, not as separate events) ----
  var ticking = false;
  function onScroll() {
    ticking = false;
    if (!cur) return;
    var de = d.documentElement, bd = d.body;
    var h = Math.max(de.scrollHeight, bd ? bd.scrollHeight : 0);
    var y = (w.pageYOffset || de.scrollTop) + w.innerHeight;
    var p = h <= w.innerHeight ? 100 : Math.min(100, Math.floor((y / h) * 100 / 25) * 25);
    if (y >= h - 2) p = 100;
    if (p > cur.sd) cur.sd = p;
  }
  if (useScroll) w.addEventListener('scroll', function () { if (!ticking) { ticking = true; (w.requestAnimationFrame || setTimeout)(onScroll); } }, { passive: true });

  // ---- outbound links + downloads ------------------------------------------------
  if (useClicks) d.addEventListener('click', function (ev) {
    var a = ev.target && ev.target.closest ? ev.target.closest('a[href]') : null;
    if (!a) return;
    var u;
    try { u = new URL(a.href, L.href); } catch (e) { return; }
    if (!/^https?:$/.test(u.protocol)) return;
    var clean = u.origin + u.pathname;
    if (dlRe.test(u.pathname) || a.hasAttribute('download')) track('File Download', { url: clean });
    else if (u.hostname.replace(/^www\./, '') !== L.hostname.replace(/^www\./, '')) track('Outbound Link', { url: clean });
  }, true);

  // ---- SPA navigation -------------------------------------------------------------
  function wrap(fn) {
    var orig = history[fn];
    if (!orig) return;
    history[fn] = function () {
      var before = href();
      var r = orig.apply(this, arguments);
      if (href() !== before) setTimeout(function () { pageview(); }, 0);
      return r;
    };
  }
  var rawReplace = history.replaceState;
  wrap('pushState'); wrap('replaceState');

  // ---- embeds -------------------------------------------------------------------------
  // Inside a frame on another site (e.g. a calculator embedded on a blog), a link that opens this site
  // outside the frame would report the embed page as its referrer. Tag such links with the parent site.
  var parentHost = '';
  try {
    if (w.self !== w.top) {
      // ancestorOrigins (Chrome, Safari) names the parent even when its referrer policy hides the referrer.
      var ao = L.ancestorOrigins && L.ancestorOrigins.length ? L.ancestorOrigins[0] : '';
      var src = ao && ao !== 'null' ? ao : firstRef;
      var ph = src ? new URL(src).hostname : '';
      if (ph && ph.replace(/^www\./, '') !== L.hostname.replace(/^www\./, '')) parentHost = ph;
      if (parentHost && !firstRef) firstRef = src.replace(/\/?$/, '/');   // the view inside the frame comes from the parent
    }
  } catch (e) {}
  function tagLink(e) {
    var a = e.target && e.target.closest && e.target.closest('a[href]');
    if (!a) return;
    var t = (a.getAttribute('target') || (d.querySelector('base[target]') || {}).target || '').toLowerCase();
    if (t === '' || t === '_self') return;                                    // stays inside the frame
    try {
      var u = new URL(a.href, L.href);
      if (!/^https?:$/.test(u.protocol) || u.hostname.replace(/^www\./, '') !== L.hostname.replace(/^www\./, '')) return;
      if (u.searchParams.has('pa_from')) return;
      u.searchParams.set('pa_from', parentHost);
      a.href = u.href;
    } catch (x) {}
  }
  if (parentHost) { d.addEventListener('click', tagLink, true); d.addEventListener('auxclick', tagLink, true); }
  // Landing page: the tag has done its job once the pageview is sent; remove it from the address bar.
  function untag() {
    if (!/[?&]pa_from=/.test(L.search) || !rawReplace) return;
    try {
      var u = new URL(L.href); u.searchParams.delete('pa_from');
      rawReplace.call(history, history.state, '', u.href);
      lastUrl = href();
    } catch (e) {}
  }
  w.addEventListener('popstate', function () { pageview(); });
  if (useHash) w.addEventListener('hashchange', function () { pageview(); });

  // ---- public API -------------------------------------------------------------------
  function track(name, props) {
    if (!name) return;
    var p = {};
    if (props && typeof props === 'object') for (var k in props) if (Object.prototype.hasOwnProperty.call(props, k)) p[k] = props[k];
    // Before the first pageview, carry the referrer so a session started by an event keeps its source.
    send({ t: 'ev', id: uid(), n: String(name).slice(0, 100), p: p, u: href(), r: cur ? '' : firstRef });
  }

  var q = (w.Analytics && w.Analytics.q) || [];
  // Analytics.track() / .pageview() reach every tracker on the page.
  var mine = { track: track, pageview: function () { pageview(true); } };
  var list = w.Analytics && w.Analytics.__list;
  if (list) list.push(mine);
  else {
    list = [mine];
    w.Analytics = { __list: list, q: q,
      track: function () { var a = arguments; for (var i = 0; i < list.length; i++) list[i].track.apply(null, a); },
      pageview: function () { for (var i = 0; i < list.length; i++) list[i].pageview(); } };
  }
  // Send the pageview right away (like Matomo/GA): if the site reloads or redirects the page just after it
  // opens, the first hit — with the real referrer (Google, Bing…) — is already recorded.
  if (sc.getAttribute('data-auto') !== 'false') pageview();
  untag();
  if (sc.hasAttribute('data-404')) track('404', { path: L.pathname });
  for (var i = 0; i < q.length; i++) track.apply(null, q[i]); // queued calls go after the pageview
})(window, document);
