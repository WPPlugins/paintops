/* PaintClarity Jobs-page live search (Mike 2026-09-10).
 * Type 3+ chars -> debounced AJAX to paintops_job_search_suggest -> a
 * dropdown of matching jobs. Click / Enter-on-a-highlighted-row opens that
 * job; Enter with nothing highlighted goes to the full Search Jobs page
 * (searchIn=all). Config comes from paintopsJobSearchCfg (printed inline by
 * paintops_render_jobs_search_box()). Result label/sub are already
 * HTML-escaped server-side before being inserted here. */
(function () {
  'use strict';
  var cfg = window.paintopsJobSearchCfg || {};
  var wrap = document.getElementById('poJobSearch');
  if (!wrap) { return; }
  var input = document.getElementById('poJobSearchInput');
  var menu = document.getElementById('poJobSearchMenu');
  if (!input || !menu) { return; }

  var minChars = cfg.minChars || 3;
  var timer = null;
  var lastQ = '';
  var items = [];
  var active = -1;
  var ctrl = null;

  function hide() {
    menu.hidden = true;
    menu.innerHTML = '';
    items = [];
    active = -1;
    input.setAttribute('aria-expanded', 'false');
  }

  function go(url) {
    if (url) { window.location.href = url; }
  }

  function enterSearch() {
    var q = (input.value || '').trim();
    if (!q) { return; }
    go(cfg.searchBase + '&searchFor=' + encodeURIComponent(q));
  }

  function highlight() {
    var els = menu.querySelectorAll('.po-js-item');
    for (var i = 0; i < els.length; i++) {
      els[i].classList.toggle('is-active', i === active);
    }
    if (active >= 0 && els[active]) {
      els[active].scrollIntoView({ block: 'nearest' });
    }
  }

  function render(results) {
    items = results || [];
    if (!items.length) {
      menu.innerHTML = '<div class="po-js-empty">No matching jobs</div>';
      menu.hidden = false;
      input.setAttribute('aria-expanded', 'true');
      active = -1;
      return;
    }
    var html = '';
    for (var i = 0; i < items.length; i++) {
      var r = items[i];
      html += '<a class="po-js-item" role="option" data-url="' + r.url + '" data-i="' + i + '">' +
        '<span class="po-js-t">' + r.label + '</span>' +
        (r.sub ? '<span class="po-js-s">' + r.sub + '</span>' : '') +
        '</a>';
    }
    menu.innerHTML = html;
    menu.hidden = false;
    input.setAttribute('aria-expanded', 'true');
    active = -1;
  }

  function fetchNow(q) {
    if (ctrl && ctrl.abort) { ctrl.abort(); }
    ctrl = ('AbortController' in window) ? new AbortController() : null;
    var url = cfg.ajaxUrl +
      '?action=' + encodeURIComponent(cfg.action) +
      '&nonce=' + encodeURIComponent(cfg.nonce) +
      '&q=' + encodeURIComponent(q);
    fetch(url, {
      credentials: 'same-origin',
      signal: ctrl ? ctrl.signal : undefined
    })
      .then(function (res) { return res.json(); })
      .then(function (json) {
        if (json && json.success && json.data) { render(json.data.results); }
      })
      .catch(function () { /* aborted or offline; leave the menu as-is */ });
  }

  input.addEventListener('input', function () {
    var q = (input.value || '').trim();
    if (q.length < minChars) { hide(); lastQ = ''; return; }
    if (q === lastQ) { return; }
    lastQ = q;
    clearTimeout(timer);
    timer = setTimeout(function () { fetchNow(q); }, 200);
  });

  input.addEventListener('keydown', function (e) {
    if (e.key === 'Enter') {
      e.preventDefault();
      if (active >= 0 && items[active]) { go(items[active].url); }
      else { enterSearch(); }
    } else if (e.key === 'ArrowDown') {
      if (items.length) { e.preventDefault(); active = (active + 1) % items.length; highlight(); }
    } else if (e.key === 'ArrowUp') {
      if (items.length) { e.preventDefault(); active = (active - 1 + items.length) % items.length; highlight(); }
    } else if (e.key === 'Escape') {
      hide();
    }
  });

  input.addEventListener('focus', function () {
    if (items.length) { menu.hidden = false; }
  });

  // mousedown (not click) so it fires before the input's blur hides the menu.
  menu.addEventListener('mousedown', function (e) {
    var a = e.target.closest ? e.target.closest('.po-js-item') : null;
    if (a) { e.preventDefault(); go(a.getAttribute('data-url')); }
  });

  document.addEventListener('click', function (e) {
    if (!wrap.contains(e.target)) { hide(); }
  });
})();
