/**
 * Live crew availability on the job form (2026-09-17).
 *
 * Re-asks the server whenever the date, the day count or the crew
 * changes, and annotates each worker row. Two badge types, and they
 * behave differently on purpose:
 *
 *   TIME OFF blocks. The row is marked, the checkbox is unticked and
 *   disabled, and submitting is refused. The server refuses it too
 *   (see the $formErr block in manage-jobs.php), so turning scripts off
 *   buys nothing; this half is for a clear answer, not for security.
 *
 *   ALREADY ON ANOTHER JOB warns. The row is marked, the box stays
 *   ticked and usable, and submitting asks once for confirmation.
 *   Overlap is legitimate here: callbacks and supervisors run two or
 *   three jobs a day.
 *
 * All conflict logic is server-side. This file sends the current form
 * state and renders the sentences that come back.
 */
(function () {
	'use strict';

	var cfg = window.paintopsAvailCfg || {};
	if (!cfg.ajax || !cfg.nonce) { return; }

	var latest = {};      // worker id -> { off, jobs }
	var seq = 0;          // guards against an older response landing last

	function el(id) { return document.getElementById(id); }
	function rows() { return document.querySelectorAll('.po-worker-row[data-po-worker]'); }

	function state() {
		return {
			year:  el('pyear') ? el('pyear').value : '',
			month: el('pmonth') ? el('pmonth').value : '',
			day:   el('pday') ? el('pday').value : '',
			days:  el('reqDays') && el('reqDays').value ? el('reqDays').value : '1'
		};
	}

	function checkedWorkers() {
		var out = [];
		rows().forEach(function (row) {
			var box = row.querySelector('input[name="reqWorkers[]"]');
			if (box && box.checked) { out.push(row.getAttribute('data-po-worker')); }
		});
		return out;
	}

	function allWorkers() {
		var out = [];
		rows().forEach(function (row) { out.push(row.getAttribute('data-po-worker')); });
		return out;
	}

	function paint() {
		rows().forEach(function (row) {
			var id = row.getAttribute('data-po-worker');
			var flags = row.querySelector('.po-worker-flags');
			var box = row.querySelector('input[name="reqWorkers[]"]');
			var info = latest[id];
			if (!flags) { return; }

			flags.innerHTML = '';
			row.classList.remove('has-timeoff', 'has-overlap');
			if (box) { box.disabled = false; box.removeAttribute('title'); }
			if (!info) { return; }

			if (info.off) {
				row.classList.add('has-timeoff');
				var b1 = document.createElement('span');
				b1.className = 'po-worker-flag is-off';
				b1.textContent = 'Time off: ' + info.off;
				flags.appendChild(b1);
				// Approved time off is not bookable, so the box cannot be
				// left ticked. Unticking rather than only disabling means
				// the posted crew matches what the form shows.
				if (box) {
					box.checked = false;
					box.disabled = true;
					box.title = 'This person has approved time off on these days.';
				}
			}

			if (info.jobs) {
				row.classList.add('has-overlap');
				var b2 = document.createElement('span');
				b2.className = 'po-worker-flag is-overlap';
				b2.textContent = 'Also booked: ' + info.jobs;
				flags.appendChild(b2);
			}
		});
	}

	function refresh() {
		var s = state();
		if (!s.year || !s.month || !s.day) { return; }
		var ids = allWorkers();
		if (!ids.length) { return; }

		var mine = ++seq;
		var body = new URLSearchParams();
		body.set('action', 'paintops_crew_availability');
		body.set('nonce', cfg.nonce);
		body.set('year', s.year);
		body.set('month', s.month);
		body.set('day', s.day);
		body.set('days', s.days);
		body.set('job_id', cfg.jobId || '0');
		ids.forEach(function (id) { body.append('workers[]', id); });

		fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.ok ? r.json() : null; })
			.then(function (j) {
				if (!j || !j.success || mine !== seq) { return; }
				latest = j.data.conflicts || {};
				paint();
			})
			.catch(function () { /* leave the last good answer on screen */ });
	}

	var timer = null;
	function schedule() {
		clearTimeout(timer);
		timer = setTimeout(refresh, 200);
	}

	['jobDate', 'reqDays'].forEach(function (id) {
		var f = el(id);
		if (f) { f.addEventListener('change', schedule); f.addEventListener('input', schedule); }
	});
	document.addEventListener('change', function (e) {
		if (e.target && e.target.name === 'reqWorkers[]') { schedule(); }
	});

	// One confirmation on submit, and only when someone ticked is
	// actually double-booked. Time off cannot reach here (the box is
	// disabled), and the server refuses it regardless.
	document.addEventListener('submit', function (e) {
		var names = [];
		checkedWorkers().forEach(function (id) {
			if (latest[id] && latest[id].jobs) {
				var row = document.querySelector('.po-worker-row[data-po-worker="' + id + '"] label');
				names.push((row ? row.textContent : 'A worker').trim() + ' is ' + latest[id].jobs);
			}
		});
		if (!names.length) { return; }
		var msg = names.length === 1
			? names[0] + '.\n\nSchedule them on this job as well?'
			: 'These people are already booked on other jobs over these dates:\n\n' + names.join('\n') + '\n\nSchedule them on this job as well?';
		if (!window.confirm(msg)) { e.preventDefault(); }
	});

	refresh();
})();
