(function () {
  'use strict';
  var CFG = window.PAINTOPS_TC || {};
  // Wording comes from the page's config (translated server-side, 1.2.083); English when a key is missing.
  var I18N = CFG.i18n || {};
  function t(key, fallback) { return (I18N && typeof I18N[key] === 'string' && I18N[key] !== '') ? I18N[key] : fallback; }
  function tn(key, n, fallback) { return t(key, fallback).replace('%d', String(n)); }
  // Mark Job Complete with no signal and no way to keep it on the phone:
  // say so plainly instead of a tap that does nothing (backlog 3).
  if (CFG.ajax && !('indexedDB' in window)) {
    document.addEventListener('submit', function (e) {
      var f = e.target;
      if (e.defaultPrevented || !f || !f.getAttribute || f.getAttribute('data-paintops-offline-complete') === null || navigator.onLine) { return; }
      e.preventDefault();
      var p = document.createElement('div'); p.className = 'paintops-tc-pending paintops-tc-notsaved'; p.setAttribute('role', 'alert');
      p.textContent = t('completeNoStore', 'You\'re offline and this phone cannot save it. Tap Mark Job Complete again when you\'re back online.');
      f.parentNode.insertBefore(p, f);
    });
  }
  if (!CFG.ajax || !('indexedDB' in window)) { return; }

  var DB_NAME = 'paintops-offline';
  var STORE = 'timeclock_outbox';
  var reconciled = false;

  // ---- tiny IndexedDB helpers -------------------------------------
  function openDB() {
    return new Promise(function (resolve, reject) {
      var req = indexedDB.open(DB_NAME, 1);
      req.onupgradeneeded = function () {
        var db = req.result;
        if (!db.objectStoreNames.contains(STORE)) {
          db.createObjectStore(STORE, { keyPath: 'op_id' });
        }
      };
      req.onsuccess = function () { resolve(req.result); };
      req.onerror = function () { reject(req.error); };
    });
  }
  function store(db, mode) { return db.transaction(STORE, mode).objectStore(STORE); }
  function idbPut(rec) {
    return openDB().then(function (db) {
      return new Promise(function (res, rej) {
        var r = store(db, 'readwrite').put(rec);
        r.onsuccess = function () { res(); };
        r.onerror = function () { rej(r.error); };
      });
    });
  }
  function idbDelete(id) {
    return openDB().then(function (db) {
      return new Promise(function (res, rej) {
        var r = store(db, 'readwrite').delete(id);
        r.onsuccess = function () { res(); };
        r.onerror = function () { rej(r.error); };
      });
    });
  }
  function idbGetAll() {
    return openDB().then(function (db) {
      return new Promise(function (res, rej) {
        var r = store(db, 'readonly').getAll();
        r.onsuccess = function () { res(r.result || []); };
        r.onerror = function () { rej(r.error); };
      });
    });
  }

  // Who is signed in on this phone (security audit, held release). A crew
  // phone can be shared: each saved tap carries the painter who made it, and
  // only that painter's taps are sent, so one painter's hours are never
  // recorded under another painter's name.
  function myUid() { return parseInt(CFG.uid, 10) || 0; }
  function isMine(o) { return !o.uid || !myUid() || o.uid === myUid(); }

  function uuid() {
    try { return crypto.randomUUID(); }
    catch (e) { return 'op-' + Date.now() + '-' + Math.random().toString(16).slice(2); }
  }

  function forms() {
    return Array.prototype.slice.call(document.querySelectorAll('form[data-paintops-timeclock]'));
  }

  // ---- UI helpers -------------------------------------------------
  // A page-level notice for the drain, which has no form to attach to
  // when it runs on My Jobs or the home screen.
  function notice(msg) {
    // The bar's one-tap form (decision 15c) has no box to hold a note, so
    // a note about it goes to the page-level banner, never into the bar.
    var f = forms().filter(function (x) { return !(x.classList && x.classList.contains('pbn-center-form')); });
    if (f.length) { showPending(f[0], msg); return; }
    var el = document.getElementById('paintops-tc-notice');
    if (!el) {
      el = document.createElement('div'); el.id = 'paintops-tc-notice'; el.className = 'paintops-tc-pending';
      el.style.cssText = 'position:fixed;left:12px;right:12px;bottom:76px;z-index:9999;padding:10px 12px;border-radius:8px;background:#fff3cd;color:#5c4a1a;border:1px solid #e0c36a;font-size:14px;';
      document.body.appendChild(el);
    }
    el.textContent = msg;
  }

  function showPending(form, msg) {
    if (form.classList && form.classList.contains('pbn-center-form')) { notice(msg); return; }
    var box = form.closest('.cs-financial-box') || form.parentNode;
    if (!box) { return; }
    var prev = box.querySelector('[data-paintops-tc-pending]');
    if (prev) { prev.parentNode.removeChild(prev); }
    var el = document.createElement('div');
    el.className = 'paintops-tc-pending';
    el.setAttribute('data-paintops-tc-pending', '1');
    el.textContent = msg;
    box.insertBefore(el, form);
  }

  function setButton(form, mode) {
    var btn = form.querySelector('button[type="submit"]');
    if (!btn) { return; }
    // The bar's one-tap button (decision 15c) keeps its icon: only its
    // label text and its colour class change.
    var lbl = btn.querySelector('.pbn-label');
    var say = function (txt) { if (lbl) { lbl.textContent = txt; } else { btn.textContent = txt; } };
    var tone = function (cls) {
      if (!btn.classList.contains('pbn-clock')) { return; }
      btn.classList.remove('pbn-clock-in', 'pbn-clock-today', 'pbn-clock-none'); btn.classList.add(cls);
      var ic = btn.querySelector('.dashicons');
      if (ic) { ic.classList.toggle('pbn-icon-stop', cls === 'pbn-clock-in'); ic.classList.toggle('dashicons-yes', cls !== 'pbn-clock-in'); }
    };
    if (mode === 'out') {
      btn.setAttribute('name', 'paintops_job_checkout');
      say(t('checkOut', 'Check Out'));
      tone('pbn-clock-in');
      btn.disabled = false;
      btn.style.opacity = '';
    } else if (mode === 'in') {
      // After an offline check-out the button offers Check In again
      // (audit 2026-10-26 P3, decision 14a): a crew with no signal all
      // day needs the afternoon punch too. The server applies the queued
      // punches in tap order, so a third one simply opens a new session.
      btn.setAttribute('name', 'paintops_job_checkin');
      say(t('checkIn', 'Check In'));
      tone('pbn-clock-today');
      btn.disabled = false;
      btn.style.opacity = '';
    } else if (mode === 'saving') {
      btn.disabled = true;
      say(t('saving', 'Saving...'));
      btn.style.opacity = '0.6';
    } else if (mode === 'done') {
      btn.disabled = true;
      say(t('savedOffline', 'Saved offline'));
      btn.style.opacity = '0.6';
    }
  }
  // Every form for the job follows a queued punch: the Time Clock box and
  // the bar's one-tap button show the same state.
  function setButtons(jobId, mode) {
    forms().forEach(function (f) {
      if ((parseInt(f.getAttribute('data-paintops-timeclock'), 10) || 0) === jobId) { setButton(f, mode); }
    });
  }

  // ---- offline submit interception --------------------------------
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form || !form.getAttribute || form.getAttribute('data-paintops-timeclock') === null) { return; }

    var submitter = e.submitter;
    var action = null;
    if (submitter && submitter.name === 'paintops_job_checkin') { action = 'in'; }
    else if (submitter && submitter.name === 'paintops_job_checkout') { action = 'out'; }
    else if (form.querySelector('[name="paintops_job_checkin"]')) { action = 'in'; }
    else if (form.querySelector('[name="paintops_job_checkout"]')) { action = 'out'; }
    if (!action) { return; }

    var jobId = parseInt(form.getAttribute('data-paintops-timeclock'), 10) || 0;
    if (!jobId) { return; }

    // EVERY punch is kept on the phone first, online too (backlog 2,
    // after 1.2.092). A live POST that failed at check-out (no signal at
    // the wrong moment, a server error, an expired page) used to lose the
    // hours with nothing on screen to say so. Now the punch sits in the
    // same outbox the offline Time Clock uses until the office has it,
    // and its own ID (op_id) means a retry can never count it twice.
    e.preventDefault();
    var live = navigator.onLine;
    var op = {
      op_id: uuid(),
      uid: myUid(),
      job_id: jobId,
      action: action,
      client_ts: Math.floor(Date.now() / 1000),
      created_at: Date.now(),
      live: live ? 1 : 0
    };
    idbPut(op).then(function () {
      if (live) {
        showPending(form, t('saving', 'Saving...'));
        setButtons(jobId, 'saving');
        pendingLive = true;
        drain();
        return;
      }
      if (action === 'in') {
        showPending(form, t('inSaved', 'Checked in and saved on your phone. It will sync automatically when you are back online.'));
        setButtons(jobId, 'out');
      } else {
        showPending(form, t('outSaved', 'Check-out saved on your phone. It will sync automatically when you are back online.'));
        setButtons(jobId, 'in');
      }
    }).catch(function () {
      if (live) {
        // The phone would not store it (private mode, full storage): send
        // the form the ordinary way rather than lose the tap.
        var h = document.createElement('input');
        h.type = 'hidden'; h.name = action === 'in' ? 'paintops_job_checkin' : 'paintops_job_checkout'; h.value = '1';
        form.appendChild(h);
        HTMLFormElement.prototype.submit.call(form);
        return;
      }
      showPending(form, t('saveFailed', 'Could not save offline on this device. Please try again when you have signal.'));
    });
  }, true);

  // ---- Mark Job Complete with no signal (backlog 3) ----------------
  // Queued in the same outbox as the Time Clock and sent by the same
  // drain, in tap order (a check-out tapped before it goes first). The
  // listener is on the bubble phase so the "Mark this job complete?"
  // confirm runs first; a Cancel there means nothing is queued.
  function completeForms() {
    return Array.prototype.slice.call(document.querySelectorAll('form[data-paintops-offline-complete]'));
  }
  function completeNote(form, msg, cls) {
    var prev = form.parentNode.querySelector('[data-paintops-complete-note]');
    if (prev) { prev.parentNode.removeChild(prev); }
    var el = document.createElement('div');
    el.className = 'paintops-tc-pending' + (cls ? ' ' + cls : '');
    el.setAttribute('data-paintops-complete-note', '1');
    el.setAttribute('role', 'status');
    el.textContent = msg;
    form.parentNode.insertBefore(el, form);
  }
  function completeButton(form, queued) {
    var b = form.querySelector('button[type="submit"]');
    if (!b) { return; }
    b.disabled = !!queued;
    b.style.opacity = queued ? '0.6' : '';
  }
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (e.defaultPrevented || !form || !form.getAttribute || form.getAttribute('data-paintops-offline-complete') === null) { return; }
    if (navigator.onLine) { return; } // live: the normal POST, unchanged
    e.preventDefault();
    var jobId = parseInt(form.getAttribute('data-paintops-offline-complete'), 10) || 0;
    if (!jobId) { return; }
    var op = { op_id: uuid(), uid: myUid(), job_id: jobId, action: 'complete', seen: form.getAttribute('data-po-seen') || '', client_ts: Math.floor(Date.now() / 1000), created_at: Date.now(), live: 0 };
    idbPut(op).then(function () {
      completeNote(form, t('completeQueued', 'You\'re offline. We\'ll mark this job complete when you\'re back online.'));
      completeButton(form, true);
    }).catch(function () {
      completeNote(form, t('completeNoStore', 'You\'re offline and this phone cannot save it. Tap Mark Job Complete again when you\'re back online.'), 'paintops-tc-notsaved');
    });
  });

  // ---- live punches that have not reached the office yet ------------
  var pendingLive = false;
  var retryTimer = null;
  var retryDelay = 3000;
  function notSaved(loggedOut) {
    var msg = loggedOut
      ? t('notSavedLogin', 'Your hours aren\'t saved yet because you are signed out. Sign in again on this phone and they will send. Don\'t close this page.')
      : t('notSaved', 'Your hours aren\'t saved yet. We\'ll keep trying. Don\'t close this page.');
    var f = forms().filter(function (x) { return !(x.classList && x.classList.contains('pbn-center-form')); });
    var el;
    if (f.length) {
      showPending(f[0], msg);
      var box = f[0].closest('.cs-financial-box') || f[0].parentNode;
      el = box ? box.querySelector('[data-paintops-tc-pending]') : null;
    } else {
      notice(msg);
      el = document.getElementById('paintops-tc-notice');
    }
    if (el) { plainNotice(el); el.setAttribute('role', 'alert'); el.classList.add('paintops-tc-notsaved'); }
  }
  function scheduleRetry() {
    if (retryTimer) { return; }
    retryTimer = setTimeout(function () { retryTimer = null; drain(); }, retryDelay);
    retryDelay = Math.min(retryDelay * 2, 30000);
  }
  // A message that should survive the reload that shows the real state.
  var FLASH = 'paintops_tc_flash';
  // warn: saved, but something needs the painter (the office email failed).
  function flash(msg, warn) { try { sessionStorage.setItem(FLASH, (warn ? '!' : '') + msg); } catch (x) {} }
  // The floating notice carries its own inline colours; clear them so the
  // saved / not-saved classes show (green / red).
  function plainNotice(el) { if (el && el.id === 'paintops-tc-notice') { el.style.background = ''; el.style.color = ''; el.style.border = ''; } }
  function showFlash() {
    var msg = null;
    try { msg = sessionStorage.getItem(FLASH); sessionStorage.removeItem(FLASH); } catch (x) {}
    if (!msg) { return; }
    var warn = msg.charAt(0) === '!';
    if (warn) { msg = msg.slice(1); }
    var f = forms().filter(function (x) { return !(x.classList && x.classList.contains('pbn-center-form')); });
    if (f.length) { showPending(f[0], msg); } else { notice(msg); }
    var el = document.querySelector('[data-paintops-tc-pending]') || document.getElementById('paintops-tc-notice');
    if (el && !warn) { plainNotice(el); el.classList.add('paintops-tc-saved'); el.setAttribute('role', 'status'); }
    if (el && warn) { el.setAttribute('role', 'alert'); }
  }
  window.addEventListener('beforeunload', function (ev) {
    if (!pendingLive) { return; }
    ev.preventDefault();
    ev.returnValue = t('leaveWarn', 'Your hours are not saved yet. Stay on this page so we can keep trying.');
    return ev.returnValue;
  });

  // ---- reconcile displayed state from pending ops (offline reloads)
  function reconcile() {
    if (reconciled) { return; }
    var fs = forms();
    var cfs = completeForms();
    if (!fs.length && !cfs.length) { return; }
    idbGetAll().then(function (ops) {
      ops = ops.filter(isMine);
      if (!ops.length) { return; }
      reconciled = true;
      cfs.forEach(function (form) {
        var jobId = parseInt(form.getAttribute('data-paintops-offline-complete'), 10) || 0;
        var queued = ops.some(function (o) { return o.job_id === jobId && o.action === 'complete'; });
        if (!queued) { return; }
        completeButton(form, true);
        completeNote(form, navigator.onLine ? t('completeSending', 'Marking this job complete...') : t('completeWaiting', 'Mark Job Complete is saved on your phone. We\'ll send it when you\'re back online.'));
      });
      ops = ops.filter(function (o) { return o.action !== 'complete'; });
      if (!ops.length) { return; }
      fs.forEach(function (form) {
        var jobId = parseInt(form.getAttribute('data-paintops-timeclock'), 10) || 0;
        var mine = ops.filter(function (o) { return o.job_id === jobId; })
                      .sort(function (a, b) { return a.created_at - b.created_at; });
        if (!mine.length) { return; }
        var last = mine[mine.length - 1];
        if (navigator.onLine) {
          // Signal is back (or never left): these are punches the office
          // does not have yet. Say so plainly while the drain sends them.
          setButton(form, last.action === 'in' ? 'out' : 'in');
          pendingLive = true;
          notSaved(false);
          return;
        }
        if (last.action === 'in') {
          setButton(form, 'out');
          showPending(form, t('inWaiting', 'A check-in is saved on your phone, waiting to sync.'));
        } else {
          setButton(form, 'in');
          showPending(form, t('outWaiting', 'A check-out is saved on your phone, waiting to sync.'));
        }
      });
    }).catch(function () {});
  }

  // ---- drain the outbox to the server -----------------------------
  var draining = false;
  function drain() {
    if (draining || !navigator.onLine) { return; }
    draining = true;
    var applied = 0;

    // Ask for a fresh nonce first: this page may have come out of the
    // service worker cache with a nonce older than 24 hours (audit
    // 2026-09-29). If that call fails we are not really online; try later.
    var freshNonce = fetch(CFG.ajax + '?action=paintops_timeclock_nonce', { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json().catch(function () { return null; }) : null; })
      .then(function (j) { if (j && j.ok && j.nonce) { CFG.nonce = j.nonce; if (j.uid) { CFG.uid = j.uid; } return true; } return 'auth'; })
      // No answer at all is no signal, not a sign-out (backlog 2).
      .catch(function () { return 'net'; });

    var stalled = false;
    var loggedOut = false;
    var stale = 0;
    var notOnJob = 0;
    var lastMessage = '';
    var lastWarn = false;
    var closedMsg = '';
    freshNonce.then(function (gotNonce) {
      if (gotNonce !== true) { stalled = true; loggedOut = gotNonce === 'auth'; return []; }
      return idbGetAll();
    }).then(function (ops) {
      // Another painter's taps stay on the phone until they sign in here.
      ops = ops.filter(isMine);
      ops.sort(function (a, b) { return a.created_at - b.created_at; });

      return ops.reduce(function (chain, op) {
        return chain.then(function (stop) {
          if (stop) { return true; }
          var body = new URLSearchParams();
          body.set('action', 'paintops_timeclock_sync');
          body.set('nonce', CFG.nonce || '');
          body.set('job_id', String(op.job_id));
          body.set('op', op.action);
          body.set('client_ts', String(op.client_ts));
          body.set('op_id', String(op.op_id));
          if (op.uid) { body.set('uid', String(op.uid)); }
          if (op.live) { body.set('live', '1'); }
          if (op.seen) { body.set('seen', String(op.seen)); }

          return fetch(CFG.ajax, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (res) {
              return res.text().then(function (txt) {
                var j = null; try { j = JSON.parse(txt); } catch (x) { j = null; }
                return { res: res, j: j };
              });
            })
            .then(function (rr) {
              var res = rr.res, j = rr.j;
              if (res.ok && j && j.ok) {
                return idbDelete(op.op_id).then(function () {
                  applied++;
                  lastWarn = j.notice === 'warn';
                  if (j.message) { lastMessage = String(j.message); }
                  else { lastMessage = op.action === 'out' ? t('hoursSaved', 'Hours saved.') : t('inSavedLive', 'Check-in saved.'); }
                  return false;
                });
              }
              // A 200 that is not our JSON (a login page, a cache page) is
              // NOT a save: keep the punch and try again.
              if (res.ok) { return true; }
              // Only a malformed entry (400 from THIS endpoint) is dropped, so
              // one bad row cannot wedge the queue. A bare 400 "0" is WordPress
              // saying nobody is signed in: keep it. 401 (logged out) and 403
              // (nonce) are about the SESSION, not the punch: keep, stop, say so.
              if (res.status === 400 && j && j.error === 'bad_request') {
                return idbDelete(op.op_id).then(function () { return false; });
              }
              if (res.status === 400) { stalled = true; loggedOut = true; return true; }
              // 409: the same punch is being written right now; try shortly.
              if (res.status === 409) { return true; }
              // 422 job_closed: a live tap on a job marked complete, refused
              // on purpose, with its own message.
              if (res.status === 422 && j && j.error === 'job_closed') {
                return idbDelete(op.op_id).then(function () { closedMsg = String(j.message || ''); return false; });
              }
              // 410: a punch older than a week, refused on purpose (1.2.080).
              // Dropped, counted, and said out loud below.
              // A queued Mark Job Complete the office's state no longer allows
              // (changed, no longer on the job, too old): dropped, with the
              // server's own plain sentence on screen.
              if ((res.status === 410 || res.status === 422) && op.action === 'complete') {
                return idbDelete(op.op_id).then(function () { closedMsg = String((j && j.message) || ''); return false; });
              }
              if (res.status === 410) {
                return idbDelete(op.op_id).then(function () { stale++; return false; });
              }
              // 422: no longer on that job. Terminal for the punch, said below;
              // kept as 403 it wedged every later punch (bad-day audit 2026-10-26).
              if (res.status === 422) {
                return idbDelete(op.op_id).then(function () { notOnJob++; return false; });
              }
              if (res.status === 401 || res.status === 403) { stalled = true; if (res.status === 401) { loggedOut = true; } }
              return true;
            })
            .catch(function () { return true; });
        });
      }, Promise.resolve(false));
    }).then(function () {
      draining = false;
      idbGetAll().then(function (left) {
        left = left.filter(isMine);
        var leftPunches = left.filter(function (o) { return o.action !== 'complete'; });
        if (left.length && !leftPunches.length && navigator.onLine) {
          // Only a Mark Job Complete is waiting: say it is being sent and
          // keep trying.
          completeForms().forEach(function (f) { completeNote(f, t('completeSending', 'Marking this job complete...')); });
          scheduleRetry();
        }
        left = leftPunches;
        if (left.length && navigator.onLine && (pendingLive || applied > 0 || stalled)) {
          // Still not at the office: say so plainly and keep trying.
          pendingLive = true;
          // The punch is safe on the phone, so the button moves on (Check
          // Out after a check-in) and the next tap queues behind it.
          left.forEach(function (o) { setButtons(o.job_id, o.action === 'in' ? 'out' : 'in'); });
          notSaved(loggedOut);
          scheduleRetry();
          return;
        }
        if (!left.length) {
          pendingLive = false; retryDelay = 3000;
          if (closedMsg) {
            var cf = completeForms();
            if (cf.length) { completeNote(cf[0], closedMsg, 'paintops-tc-notsaved'); completeButton(cf[0], false); } else { notice(closedMsg); }
            forms().forEach(function (f) { var b = f.querySelector('button[type="submit"]'); if (b) { b.disabled = false; b.style.opacity = ''; } });
          }
        }
        if (left.length && stalled) {
          notice(t('stalled', 'Your saved check-ins have not reached the office yet. Open this page again once you are online and signed in; they will send automatically.'));
        } else if (notOnJob > 0) {
          notice(t('notOnJob', 'A check-in or check-out saved on this phone was for a job you are no longer on, so it could not be sent. Please give the office the times.'));
        } else if (stale > 0) {
          notice(stale === 1 ? t('staleOne', 'A check-in or check-out saved on this phone was more than a week old and could not be sent. Please give the office the times so they can be entered by hand.') : tn('staleMany', stale, '%d check-ins or check-outs saved on this phone were more than a week old and could not be sent. Please give the office the times so they can be entered by hand.'));
        }
      }).catch(function () {});
      // If anything synced and we're looking at a Time Clock, refresh once
      // so the page shows the real server state (logged hours, etc.).
      if (applied > 0 && stale === 0 && notOnJob === 0 && navigator.onLine) {
        idbGetAll().then(function (left) {
          if (left.filter(isMine).length) { return; }
          if (forms().length || completeForms().length) { flash(lastMessage || t('hoursSaved', 'Hours saved.'), lastWarn); window.location.reload(); }
          else { notice(lastMessage || t('hoursSaved', 'Hours saved.')); var n = document.getElementById('paintops-tc-notice'); if (n && !lastWarn) { plainNotice(n); n.classList.add('paintops-tc-saved'); } }
        }).catch(function () {});
      }
    }).catch(function () { draining = false; if (pendingLive) { notSaved(false); scheduleRetry(); } });
  }

  // ---- boot -------------------------------------------------------
  showFlash();
  reconcile();
  drain();
  window.addEventListener('online', function () { retryDelay = 3000; drain(); });
  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') { drain(); } });
})();
