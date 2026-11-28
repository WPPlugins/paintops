(function () {
  var CFG = window.paintopsPwaCfg || {};
  // Wording comes from the page's config (translated server-side, 1.2.083); English when a key is missing.
  var I18N = CFG.i18n || {};
  function t(key, fallback) { return (I18N && typeof I18N[key] === 'string' && I18N[key] !== '') ? I18N[key] : fallback; }
  var SW_URL = CFG.swUrl;
  var PRECACHE_URL = CFG.precacheUrl;
  var SCOPE = CFG.scope;
  if (!SW_URL) { return; }

  // --- Offline banner -----------------------------------------------
  var banner = document.getElementById('paintops-offline-banner');
  function paintOffline() {
    if (!banner) return;
    // A page the service worker served from its cache already carries its
    // own banner (#po-offline-banner, injected at the top of <body>), so
    // this one stays down there or the two stack (audit 2026-09-29).
    var swBanner = document.getElementById('po-offline-banner');
    if (navigator.onLine || swBanner) { banner.classList.remove('is-visible'); }
    else { banner.classList.add('is-visible'); }
  }
  window.addEventListener('online', paintOffline);
  window.addEventListener('offline', paintOffline);
  paintOffline();

  // --- Service worker -----------------------------------------------
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
      navigator.serviceWorker.register(SW_URL, { scope: SCOPE })
        .catch(function (err) {
          if (window.console && console.warn) {
            console.warn('[PaintClarity] service worker registration failed', err);
          }
        });

      // THE SIGN-IN BOX ONLY (data-po-signed-out), not every box that
      // shares its class: "You do not have access to this job" and the
      // vehicle log's refusal use the same styling for a signed-in painter,
      // and clearing the saved pages and photos on those would strip the
      // phone of its offline copies over a reassigned job (review of
      // 1.2.081).
      if (document.querySelector('.paintops-login-required[data-po-signed-out]')) {
        // Signed out on a shared device: clear cached job pages and the
        // photos and receipts saved with them.
        navigator.serviceWorker.ready.then(function (reg) {
          if (reg && reg.active) {
            reg.active.postMessage({ type: 'paintops-clear-pages' });
          }
        }).catch(function () {});
        // A punch saved on this phone while the login lapsed is still in
        // the outbox (the Time Clock client only runs when signed in), so
        // say so beside the login box instead of letting the drain's own
        // notice vanish in the reload (audit 2026-10-13, painter P3). It
        // sends by itself after the next sign-in.
        paintopsNoteQueuedPunches();
      } else {
        // Logged in: pre-cache today's jobs once per session while online.
        paintopsPrecacheToday();
      }
    });
  }

  // --- Pre-cache today's scheduled jobs (tier 2) ---------------------
  function paintopsNoteQueuedPunches() {
    if (!('indexedDB' in window)) { return; }
    try {
      var req = indexedDB.open('paintops-offline', 1);
      req.onupgradeneeded = function () {
        var db = req.result;
        if (!db.objectStoreNames.contains('timeclock_outbox')) { db.createObjectStore('timeclock_outbox', { keyPath: 'op_id' }); }
      };
      req.onsuccess = function () {
        var db = req.result;
        try {
          var r = db.transaction('timeclock_outbox', 'readonly').objectStore('timeclock_outbox').count();
          r.onsuccess = function () {
            var n = r.result || 0;
            if (!n) { return; }
            var box = document.querySelector('.paintops-login-required[data-po-signed-out]');
            if (!box || box.querySelector('.paintops-tc-queued-note')) { return; }
            var p = document.createElement('p');
            p.className = 'paintops-tc-queued-note';
            p.style.cssText = 'margin:10px 0 0;padding:10px 12px;border-radius:8px;background:#fff3cd;color:#5c4a1a;border:1px solid #e0c36a;font-size:14px;';
            p.textContent = (n === 1 ? t('queuedOne', 'A check-in or check-out saved on this phone is waiting to send. Log in and it will send on its own.') : t('queuedMany', '%d check-ins or check-outs saved on this phone are waiting to send. Log in and it will send on its own.').replace('%d', String(n)));
            box.appendChild(p);
          };
        } catch (e) { /* no store yet */ }
      };
    } catch (e) { /* IndexedDB unavailable */ }
  }

  function paintopsPrecacheToday() {
    if (!navigator.onLine) { return; }
    try { if (sessionStorage.getItem('paintops_precached') === '1') { return; } } catch (e) {}
    navigator.serviceWorker.ready.then(function (reg) {
      if (!reg || !reg.active) { return; }
      fetch(PRECACHE_URL, { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (data) {
          if (data && Array.isArray(data.urls) && data.urls.length) {
            reg.active.postMessage({ type: 'paintops-precache', urls: data.urls });
          }
          try { sessionStorage.setItem('paintops_precached', '1'); } catch (e) {}
        })
        .catch(function () {});
    }).catch(function () {});
  }

  // --- Install chip (Add to Home Screen) ----------------------------
  var chip = document.getElementById('paintops-install-chip');
  var deferredPrompt = null;
  // Remembered dismissal (restored 2026-07-22, the v1.0.106 fix was lost
  // in a later rewrite of this file): without this, the X only hid the
  // chip for the current page load and it came back on every navigation.
  // try/catch: localStorage can throw in private browsing.
  function chipDismissed() {
    try { return localStorage.getItem('paintops_install_dismissed') === '1'; } catch (err) { return false; }
  }
  window.addEventListener('beforeinstallprompt', function (e) {
    e.preventDefault();
    deferredPrompt = e;
    if (chip && !chipDismissed()) { chip.classList.add('is-visible'); }
  });
  // iPhone and iPad never fire beforeinstallprompt, so nothing ever told an
  // iOS painter the app can be installed (audit 2026-09-29). Safari outside
  // an installed app: show the chip with the two taps it takes. Tapping the
  // chip dismisses it, there is no prompt to hand off to.
  var isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  var isStandalone = (window.navigator.standalone === true) || (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches);
  var iosHint = false;
  if (chip && isIOS && !isStandalone && !chipDismissed()) {
    iosHint = true;
    var label = chip.querySelector('span');
    if (label) { label.textContent = t('iosInstall', 'Install: tap Share, then Add to Home Screen'); }
    chip.classList.add('is-visible');
  }
  if (chip) {
    chip.addEventListener('click', function (e) {
      // The little x dismisses the chip without prompting, and remembers.
      if (e.target && e.target.getAttribute('data-role') === 'dismiss') {
        try { localStorage.setItem('paintops_install_dismissed', '1'); } catch (err) {}
        chip.classList.remove('is-visible');
        return;
      }
      if (iosHint || !deferredPrompt) {
        try { localStorage.setItem('paintops_install_dismissed', '1'); } catch (err) {}
        chip.classList.remove('is-visible'); return;
      }
      deferredPrompt.prompt();
      deferredPrompt.userChoice.finally(function () {
        deferredPrompt = null;
        chip.classList.remove('is-visible');
      });
    });
  }
  window.addEventListener('appinstalled', function () {
    if (chip) { chip.classList.remove('is-visible'); }
  });
})();
