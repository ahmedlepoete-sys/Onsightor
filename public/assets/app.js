(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function flag(cc) { return /^[a-z]{2}$/.test(cc || '') ? '<img class="flag" src="assets/flags/' + cc + '.svg" alt="" width="18" height="12">' : '<span class="flag none"></span>'; }
  function num(n) { n = +n || 0; return n >= 10000 ? (n / 1000).toFixed(1).replace(/\.0$/, '') + 'k' : n.toLocaleString('en'); }

  // pop-up menus (website switcher, Manage): close on outside click or Escape, one open at a time
  $$('details.pop').forEach(function (d) {
    d.addEventListener('toggle', function () { if (d.open) $$('details.pop').forEach(function (o) { if (o !== d) o.open = false; }); });
    d.addEventListener('keydown', function (e) { if (e.key === 'Escape' && d.open) { d.open = false; d.querySelector('summary').focus(); } });
  });
  document.addEventListener('click', function (e) { $$('details.pop[open]').forEach(function (d) { if (!d.contains(e.target)) d.open = false; }); });
  var sw = $('[data-switch]');
  if (sw) {
    document.addEventListener('click', function (e) { if (sw.open && !sw.contains(e.target)) sw.open = false; });
    sw.addEventListener('keydown', function (e) {
      var links = $$('.sw-list a', sw), i = links.indexOf(document.activeElement);
      if (e.key === 'Escape' && sw.open) { sw.open = false; sw.querySelector('summary').focus(); e.stopPropagation(); }
      else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        if (!sw.open) sw.open = true;
        var n = i < 0 ? (e.key === 'ArrowDown' ? 0 : links.length - 1) : (i + (e.key === 'ArrowDown' ? 1 : -1) + links.length) % links.length;
        links[n].focus();
      }
    });
    sw.addEventListener('toggle', function () { if (sw.open) { var on = $('.sw-list a.on', sw); if (on) on.scrollIntoView({ block: 'nearest' }); } });
  }
  // Report tables update in place (tabs, sorting, search, paging, rows per page): fetch the new version of the
  // page and swap only the table card. Links/forms still work without JavaScript; the address bar is updated so
  // refresh and sharing keep the same view. Clicking a row (a filter) still reloads: it changes the whole page.
  function swapCard(card, url, refocus) {
    if (!window.fetch || !window.DOMParser) { location.href = url; return; }
    card.setAttribute('aria-busy', 'true');
    card.classList.add('is-loading');
    fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { if (!r.ok || r.redirected) throw new Error('HTTP ' + r.status); return r.text(); })
      .then(function (html) {
        var fresh = new DOMParser().parseFromString(html, 'text/html').querySelector('.card.report');
        if (!fresh) throw new Error('no table');
        card.replaceWith(fresh);
        history.replaceState(history.state, '', url);
        if (refocus) refocus(fresh);
      })
      .catch(function () { location.href = url; });   // fall back to a normal page load
  }
  // Swap the whole page content (filters, figures, chart, table) in place; Back/Forward work.
  var mainBusy = false;
  function swapMain(url, push) {
    var main = document.getElementById('main');
    if (!main || !window.fetch || !window.DOMParser || !history.pushState) { location.href = url; return; }
    if (mainBusy) return; mainBusy = true;
    main.setAttribute('aria-busy', 'true'); main.classList.add('is-loading');
    fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { if (!r.ok || r.redirected) throw new Error('HTTP ' + r.status); return r.text(); })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html'), fresh = doc.getElementById('main');
        if (!fresh) throw new Error('no main');
        var y = window.scrollY, rep = main.querySelector('.card.report'), off = rep ? rep.getBoundingClientRect().top : null;
        main.innerHTML = fresh.innerHTML;
        main.removeAttribute('aria-busy'); main.classList.remove('is-loading');
        if (doc.title) document.title = doc.title;
        if (push) history.pushState({ pa: 1 }, '', url);
        init(main);
        // keep the table where it was on screen, so the click lands on the new list
        var nr = main.querySelector('.card.report');
        if (nr && off !== null) window.scrollTo(0, Math.max(0, y + nr.getBoundingClientRect().top - off));
        var h = nr && nr.querySelector('.tabs a.on'); if (h) h.focus({ preventScroll: true });
        mainBusy = false;
      })
      .catch(function () { location.href = url; });
  }
  window.addEventListener('popstate', function () {
    if (document.querySelector('#main .card.report')) swapMain(location.href, false);
  });
  document.addEventListener('click', function (e) {
    if (!plainClick(e) || !e.target.closest) return;
    var a = e.target.closest('a.filt');
    if (!a || !document.getElementById('main')) return;
    e.preventDefault();
    swapMain(a.href, true);
  });

  function plainClick(e) { return e.button === 0 && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey && !e.defaultPrevented; }

  document.addEventListener('click', function (e) {
    if (!plainClick(e) || !e.target.closest) return;
    var a = e.target.closest('a.sort, .tabs a, .pager a, a.clear-q');
    var card = a && a.closest('.card.report');
    if (!card) return;
    e.preventDefault();
    var url = a.href;
    if (a.matches('a.sort')) {
      var key = a.getAttribute('data-key');
      swapCard(card, url, function (f) { var x = key && f.querySelector('a.sort[data-key="' + key + '"]'); if (x) x.focus({ preventScroll: true }); });
    } else if (a.matches('a.clear-q')) {
      swapCard(card, url, function (f) { var x = f.querySelector('form.search input[type="search"]'); if (x) x.focus({ preventScroll: true }); });
    } else if (a.closest('.tabs')) {
      swapCard(card, url, function (f) { var x = f.querySelector('.tabs a.on'); if (x) x.focus({ preventScroll: true }); });
    } else {   // pager: keep the table in view
      swapCard(card, url, function (f) { f.scrollIntoView({ block: 'start', behavior: 'instant' in document.documentElement.style ? 'instant' : 'auto' }); var x = f.querySelector('.pager a'); if (x) x.focus({ preventScroll: true }); });
    }
  });

  function formUrl(form) {
    var u = new URL(form.getAttribute('action') || location.pathname, location.href);
    u.search = new URLSearchParams(new FormData(form)).toString();
    return u.href;
  }
  document.addEventListener('submit', function (e) {
    var form = e.target, card = form.closest && form.closest('.card.report');
    if (!card || (form.method || 'get').toLowerCase() !== 'get') return;
    e.preventDefault();
    var name = document.activeElement && document.activeElement.name;
    swapCard(card, formUrl(form), function (f) {
      var x = name && f.querySelector('form [name="' + name + '"]');
      if (x) { x.focus({ preventScroll: true }); if (x.setSelectionRange && x.value) { try { x.setSelectionRange(x.value.length, x.value.length); } catch (er) {} } }
    });
  });

  // delegated, so it keeps working inside swapped tables
  document.addEventListener('change', function (e) {
    var el = e.target;
    if (!el.matches || !el.matches('[data-autosubmit]') || !el.form) return;
    var card = el.closest('.card.report');
    if (card && (el.form.method || 'get').toLowerCase() === 'get') {
      var name = el.name;
      swapCard(card, formUrl(el.form), function (f) { var x = f.querySelector('[name="' + name + '"][data-autosubmit]'); if (x) x.focus({ preventScroll: true }); });
    } else el.form.submit();
  });

  function setMenu(open) {
    var side = document.getElementById('side'); if (!side) return;
    side.classList.toggle('open', open); document.body.classList.toggle('menu-open', open);
    var b = $('.menu-btn'); if (b) { b.setAttribute('aria-expanded', open ? 'true' : 'false'); b.textContent = open ? '✕' : '☰'; b.setAttribute('aria-label', open ? 'Close menu' : 'Open menu'); }
  }
  $$('[data-toggle]').forEach(function (b) { b.addEventListener('click', function () { setMenu(!document.body.classList.contains('menu-open')); }); });
  var bd = $('.backdrop'); if (bd) bd.addEventListener('click', function () { setMenu(false); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { setMenu(false); if (tip) tip.hidden = true; } });

  // ---- chart tooltip ---------------------------------------------------------
  var tip = $('#tip');
  // Bindings for content inside <main>; run again after main is swapped in place.
  function init(root) {
  $$('[data-range]', root).forEach(function (el) {
    el.addEventListener('change', function () {
      var c = $('.custom', el.form);
      if (el.value === 'custom') { c.hidden = false; } else { el.form.from && (el.form.from.disabled = true); el.form.to && (el.form.to.disabled = true); el.form.submit(); }
    });
  });

  $$('[data-copy]', root).forEach(function (b) {
    b.addEventListener('click', function () {
      var t = document.getElementById(b.getAttribute('data-copy')).textContent;
      (navigator.clipboard ? navigator.clipboard.writeText(t) : Promise.reject()).then(function () {
        b.textContent = 'Copied'; setTimeout(function () { b.textContent = 'Copy'; }, 1500);
      }, function () { window.prompt('Copy:', t); });
    });
  });

  $$('[data-toggle-el]', root).forEach(function (b) { b.addEventListener('click', function (e) { e.preventDefault(); var el = document.getElementById(b.getAttribute('data-toggle-el')); el.hidden = !el.hidden; var f = el.querySelector('input:not([type=hidden]),select'); if (f && !el.hidden) f.focus(); }); });
  $$('select[data-goal-type]', root).forEach(function (s) {
    function upd() { var ev = s.value === 'event'; $$('[data-goal-ev]').forEach(function (e) { e.hidden = !ev; }); var m = document.getElementById('goalMatch'); if (m) { m.placeholder = ev ? 'signup' : '/thank-you or /blog/*'; m.setAttribute('list', ev ? 'evNames' : 'pagePaths'); } }
    s.addEventListener('change', upd); upd();
  });
  $$('form[data-confirm]', root).forEach(function (f) { f.addEventListener('submit', function (e) { if (!window.confirm(f.getAttribute('data-confirm'))) e.preventDefault(); }); });

  function placeTip(e) { tip.style.left = Math.min(window.innerWidth - tip.offsetWidth - 8, e.clientX + 14) + 'px'; tip.style.top = (e.clientY + 14) + 'px'; }
  $$('.chart-box', root).forEach(function (box) {
    var plot = $('.plot', box), cur = $('.cursor', box), dv = $('.dot.dv', box), dp = $('.dot.dp', box);
    var lv = box.getAttribute('data-lv') || 'visitors', lp = box.getAttribute('data-lp') || 'pageviews';
    $$('rect.hit', box).forEach(function (r) {
      r.addEventListener('mouseenter', function () {
        var x = r.getAttribute('data-x') + '%';
        cur.style.left = x; cur.hidden = false;
        dv.style.left = x; dv.style.top = r.getAttribute('data-yv') + '%'; dv.hidden = false;
        dp.style.left = x; dp.style.top = r.getAttribute('data-yp') + '%'; dp.hidden = false;
        tip.innerHTML = '<b>' + esc(r.getAttribute('data-l')) + '</b><span><i class="sw vi"></i>' + num(r.getAttribute('data-v')) + ' ' + esc(lv) + '</span><span><i class="sw pv"></i>' + num(r.getAttribute('data-p')) + ' ' + esc(lp) + '</span>';
        tip.hidden = false;
      });
      r.addEventListener('mousemove', placeTip);
    });
    plot.addEventListener('mouseleave', function () { tip.hidden = true; cur.hidden = dv.hidden = dp.hidden = true; });
    $$('.note-flag', box).forEach(function (f) {
      function show(e) { tip.innerHTML = '<b>✎ ' + esc(f.getAttribute('data-l')) + '</b><span>' + esc(f.getAttribute('data-note')) + '</span>'; tip.hidden = false; if (e && e.clientX) placeTip(e); else { var b = f.getBoundingClientRect(); tip.style.left = Math.min(window.innerWidth - tip.offsetWidth - 8, b.left) + 'px'; tip.style.top = (b.bottom + 6) + 'px'; } }
      f.addEventListener('mouseenter', show); f.addEventListener('mousemove', placeTip); f.addEventListener('focus', show);
      f.addEventListener('click', show);
      f.addEventListener('mouseleave', function () { tip.hidden = true; }); f.addEventListener('blur', function () { tip.hidden = true; });
    });
  });

  // ---- world map tooltip ------------------------------------------------------
  $$('.map-wrap', root).forEach(function (wrap) {
    var metric = wrap.getAttribute('data-metric') || 'visitors';
    $$('path[data-cc]', wrap).forEach(function (p) {
      p.addEventListener('mouseenter', function () {
        tip.innerHTML = '<b>' + flag(p.getAttribute('data-cc').toLowerCase()) + ' ' + esc(p.getAttribute('data-name')) + '</b><span>' + num(p.getAttribute('data-v')) + ' ' + esc(metric) + '</span>';
        tip.hidden = false;
      });
      p.addEventListener('mousemove', function (e) {
        tip.style.left = Math.min(window.innerWidth - tip.offsetWidth - 8, e.clientX + 14) + 'px';
        tip.style.top = (e.clientY + 14) + 'px';
      });
      p.addEventListener('mouseleave', function () { tip.hidden = true; });
    });
  });

  }
  init(document);

  // ---- real-time ---------------------------------------------------------------
  var rt = $('#rt');
  if (!rt) return;
  function list(rows, fmt) {
    if (!rows || !rows.length) return '<p class="empty">Nobody right now.</p>';
    var max = Math.max.apply(null, rows.map(function (r) { return +r.visitors; })) || 1;
    return '<ol>' + rows.map(function (r) {
      return '<li><div class="row"><div class="bar" style="width:' + (r.visitors / max * 100).toFixed(1) + '%"></div><span class="lbl">' + fmt(r) + '</span><span class="val">' + num(r.visitors) + '</span></div></li>';
    }).join('') + '</ol>';
  }
  function ico(u) { return u ? '<img class="src-ico" src="' + esc(u) + '" width="16" height="16" alt="" loading="lazy">' : ''; }
  function render(d) {
    $('[data-rt="active"]', rt).textContent = d.active;
    $('[data-rt="pageviews_30m"]', rt).textContent = d.pageviews_30m;
    var pm = new Array(30).fill(0);
    (d.per_minute || []).forEach(function (r) { if (r.m >= 0 && r.m < 30) pm[29 - r.m] = +r.n; });
    var mx = Math.max.apply(null, pm) || 1;
    $('[data-rt="per_minute"]', rt).innerHTML = pm.map(function (n, i) { return '<i title="' + (29 - i) + ' min ago: ' + n + '" style="height:' + Math.max(4, n / mx * 100) + '%"></i>'; }).join('');
    $('[data-rt="pages"]', rt).innerHTML = list(d.pages, function (r) { return '<span class="mono">' + esc(r.label) + '</span>'; });
    $('[data-rt="sources"]', rt).innerHTML = list(d.sources, function (r) { return ico(r.icon) + esc(r.label); });
    $('[data-rt="countries"]', rt).innerHTML = list(d.countries, function (r) { return flag(r.flag) + ' ' + esc(r.name || r.label); });
    var rec = d.recent || [];
    $('[data-rt="recent"]', rt).innerHTML = !rec.length ? '<p class="empty">No activity in the last 30 minutes.</p>' :
      '<table class="tbl rt-recent"><tbody>' + rec.map(function (e) {
        var what = e.name === 'pageview' ? 'Viewed' : '<span class="tag">' + esc(e.name) + '</span>';
        var when = e.ago || new Date(e.ts * 1000).toLocaleTimeString();
        return '<tr><td class="sub">' + esc(when) + '</td><td>' + what + ' <span class="mono">' + esc(e.path || '') + '</span></td><td>' + (e.country ? flag(e.flag) + ' ' : '') + esc(e.city || e.country || '') + '</td><td class="sub">' + esc(e.device || '') + (e.browser ? (e.device ? ' · ' : '') + ico(e.bicon) + esc(e.browser) : '') + '</td><td class="sub">' + ico(e.icon) + esc(e.source || 'Direct') + '</td></tr>';
      }).join('') + '</tbody></table>';
  }
  try { render(JSON.parse($('#rt-initial').textContent)); } catch (e) {}
  var src = rt.getAttribute('data-src');
  function poll() {
    if (document.visibilityState !== 'visible') return;
    fetch(src, { credentials: 'same-origin', cache: 'no-store' }).then(function (r) {
      if (r.status === 401) { location.href = 'index.php?p=login'; return null; }
      return r.ok ? r.json() : null;
    }).then(function (d) { if (d) render(d); }).catch(function () {});
  }
  setInterval(poll, 10000);
  document.addEventListener('visibilitychange', poll);
})();

// Bell: opening it marks new announcements as read (the dot goes away); dismiss/mark-read forms work without JS too.
(function () {
  'use strict';
  var pop = document.querySelector('.bell-pop[data-unread]');
  if (!pop) return;
  pop.addEventListener('toggle', function () {
    if (!pop.open || !pop.hasAttribute('data-unread')) return;
    var f = pop.querySelector('.notif-read');
    if (!f) return;
    var body = new FormData(f);
    body.append('ajax', '1');
    fetch(f.getAttribute('action'), { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) return;
      pop.removeAttribute('data-unread');
      if (!pop.querySelector('.notif-update')) { var d = pop.querySelector('.bell-dot'); if (d) d.remove(); }
      pop.querySelectorAll('.is-unread').forEach(function (n) { n.classList.remove('is-unread'); });
      f.remove();
    }).catch(function () {});
  });
})();
