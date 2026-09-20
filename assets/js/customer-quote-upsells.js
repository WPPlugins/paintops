/**
 * Optional add-ons on the customer's quote page (2026-09-16).
 *
 * Ticking a box changes what the customer is agreeing to, so the hero
 * total and the deposit sentence both have to follow, or the page ends up
 * showing one number while the Stripe page charges against another.
 *
 * NO PRICING MATH HAPPENS HERE. paintopsUpsellCombos is a lookup table
 * the server built with paintops_calculate_deposit() itself, one entry
 * per total the customer can reach. This file adds up the per-checkbox
 * data-add values to find the total, then looks the rest up. That keeps
 * the deposit tiers in exactly one place in the codebase, and the server
 * recomputes everything again on submit regardless of what ran here.
 */
(function () {
	'use strict';

	var base = (typeof paintopsUpsellBaseTotal === 'number') ? paintopsUpsellBaseTotal : 0;
	var combos = Array.isArray(paintopsUpsellCombos) ? paintopsUpsellCombos : [];
	var symbol = (typeof paintopsUpsellCurrency === 'string') ? paintopsUpsellCurrency : '$';
	var plan = (typeof paintopsUpsellPlan === 'string') ? paintopsUpsellPlan : '';

	function money(n) {
		return symbol + n.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
	}

	function trimPct(n) {
		return String(Math.round(n * 100) / 100);
	}

	function boxes() {
		return document.querySelectorAll('.paintops-upsell-box');
	}

	function currentTotal() {
		var total = base;
		boxes().forEach(function (box) {
			if (!box.checked) { return; }
			var add = parseFloat(box.getAttribute('data-add'));
			if (!isNaN(add)) { total += add; }
		});
		return Math.round(total * 100) / 100;
	}

	function lookup(total) {
		for (var i = 0; i < combos.length; i++) {
			if (Math.abs(combos[i].total - total) < 0.005) { return combos[i]; }
		}
		return null;
	}

	function render() {
		var total = currentTotal();

		var hero = document.getElementById('paintops-quote-total');
		if (hero) { hero.textContent = money(total); }

		var note = document.getElementById('paintops-total-note');
		if (note) {
			var picked = 0;
			boxes().forEach(function (b) { if (b.checked) { picked++; } });
			note.textContent = picked === 0
				? 'Base quote. Tick any add-ons below and this total updates.'
				: (picked === 1 ? 'Base quote plus 1 add-on.' : 'Base quote plus ' + picked + ' add-ons.');
		}

		var line = document.getElementById('paintops-deposit-line');
		var combo = lookup(total);
		// No matching entry means the server and this page disagree about
		// what is on offer. Leaving the sentence exactly as the server
		// rendered it is the safe failure: the submit is authoritative.
		if (!line || !combo) { return; }

		if (combo.requires) {
			var html = '<p>A deposit of <strong>' + money(combo.deposit) + '</strong> (' +
				trimPct(combo.percent) + '% of the work) is required before work begins. The remaining <strong>' +
				money(combo.remaining) + '</strong> is due upon completion.</p>';
			// The card fee disclosure lives inside this sentence block, so
			// it has to be rebuilt with it or ticking an add-on would make
			// the fee notice silently disappear.
			if (combo.fee > 0.005) {
				html += '<p style="font-size:13px;color:#666;">Paying by card adds a ' + trimPct(combo.feePct) +
					'% processing fee of ' + money(combo.fee) + ', so the card is charged ' +
					money(combo.deposit + combo.fee) +
					'. The fee covers card processing and does not reduce what is left on the job.</p>';
			}
			line.innerHTML = html;
		} else if (plan === 'no_deposit') {
			line.innerHTML = '<p>No deposit is required for this job. Payment is due upon completion of work.</p>';
		} else {
			line.innerHTML = '<p>Payment is due upon completion of work.</p>';
		}
	}

	document.addEventListener('change', function (e) {
		if (e.target && e.target.classList.contains('paintops-upsell-box')) { render(); }
	});

	render();
})();
