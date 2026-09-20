/**
 * Optional add-ons on the quote form (2026-09-16).
 *
 * Two jobs, both small: keep the row list repeatable up to the cap, and
 * suggest a cost the first time a price is typed. The suggestion is the
 * itemize card's markup rule run backwards (price / (1 + markup)), which
 * is the same arithmetic that produced the quote total above it, so the
 * two halves of the form agree by construction rather than by habit.
 *
 * The suggestion only ever fills an EMPTY cost box, and only until the
 * user touches that box, because a guess that overwrites a real figure is
 * worse than no guess at all.
 */
(function () {
	'use strict';

	var max = (typeof paintopsUpsellMax === 'number' && paintopsUpsellMax > 0) ? paintopsUpsellMax : 6;
	var markup = (typeof paintopsUpsellMarkup === 'number') ? paintopsUpsellMarkup : 0;
	var symbol = (typeof paintopsUpsellSymbol === 'string') ? paintopsUpsellSymbol : '$';

	function list() { return document.getElementById('po-ups-list'); }
	function rows() { var l = list(); return l ? l.querySelectorAll('.po-ups-row') : []; }

	function syncAddButton() {
		var btn = document.getElementById('po-ups-add');
		if (btn) { btn.style.display = (rows().length >= max) ? 'none' : ''; }
	}

	function rowHtml() {
		return '<div class="po-ups-main">' +
				'<input type="text" name="upsell_title[]" maxlength="190" placeholder="Add-on title, e.g. Master bedroom">' +
				'<textarea name="upsell_desc[]" rows="2" placeholder="What it covers (optional)"></textarea>' +
			'</div>' +
			'<div class="po-ups-money">' +
				'<label>Price <span>' + symbol + '</span>' +
					'<input type="number" step="1" min="0" max="500000" inputmode="numeric" class="po-ups-price" name="upsell_price[]">' +
				'</label>' +
				'<label>Your cost <span>' + symbol + '</span>' +
					'<input type="number" step="1" min="0" max="500000" inputmode="numeric" class="po-ups-cost" name="upsell_cost[]">' +
				'</label>' +
				'<button type="button" class="button po-ups-remove">Remove</button>' +
			'</div>';
	}

	document.addEventListener('click', function (e) {
		if (e.target && e.target.id === 'po-ups-add') {
			var l = list();
			if (!l || rows().length >= max) { return; }
			var row = document.createElement('div');
			row.className = 'po-ups-row';
			row.innerHTML = rowHtml();
			l.appendChild(row);
			syncAddButton();
			var first = row.querySelector('input[name="upsell_title[]"]');
			if (first) { first.focus(); }
			return;
		}

		if (e.target && e.target.classList.contains('po-ups-remove')) {
			var tr = e.target.closest('.po-ups-row');
			if (!tr) { return; }
			// Never leave the list empty: clear the last row instead of
			// removing it, so there is always somewhere to type.
			if (rows().length <= 1) {
				tr.querySelectorAll('input, textarea').forEach(function (f) { f.value = ''; });
				delete tr.dataset.costTouched;
			} else {
				tr.remove();
			}
			syncAddButton();
		}
	});

	document.addEventListener('input', function (e) {
		if (!e.target) { return; }

		if (e.target.classList.contains('po-ups-cost')) {
			var ownRow = e.target.closest('.po-ups-row');
			if (ownRow) { ownRow.dataset.costTouched = '1'; }
			return;
		}

		if (e.target.classList.contains('po-ups-price')) {
			var row = e.target.closest('.po-ups-row');
			if (!row || row.dataset.costTouched === '1') { return; }
			var cost = row.querySelector('.po-ups-cost');
			if (!cost || cost.readOnly) { return; }
			var price = parseFloat(e.target.value);
			if (isNaN(price) || price <= 0 || markup <= -100) { cost.value = ''; return; }
			cost.value = String(Math.round(price / (1 + (markup / 100))));
		}
	});

	syncAddButton();
})();
