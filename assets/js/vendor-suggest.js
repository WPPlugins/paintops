/*
 * "Did you mean" for a new vendor name.
 *
 * The books collect the same paint store three times: Sherwin Williams,
 * Sherwin-Williams, sherwin williams. An exact match is snapped server side
 * (paintops_vendor_resolve_typed), which handles capitalization and stray
 * spaces on its own. THIS handles the rest, and deliberately only ASKS:
 * punctuation and legal tails can genuinely separate two companies, so the
 * painter decides, and once they accept, the name saved IS the existing one,
 * so the next receipt matches exactly and nothing is asked again.
 *
 * Config arrives as window.paintopsVendorSuggest, a list of
 * {select, other, vendors:[{label, loose}]}, one per form on the page.
 */
(function () {
    'use strict';

    function loose(name) {
        // Must stay in step with paintops_vendor_loose_key() in paintops.php.
        var k = String(name || '').toLowerCase().trim().replace(/&/g, ' and ');
        k = k.replace(/\b(the|inc|incorporated|llc|l\.l\.c|ltd|co|corp|corporation|company)\b/g, ' ');
        return k.replace(/[^a-z0-9]+/g, '');
    }

    // Edit distance, capped: we only care whether it is 1 or 2.
    function within(a, b, max) {
        if (Math.abs(a.length - b.length) > max) { return false; }
        var prev = [], cur = [], i, j;
        for (j = 0; j <= b.length; j++) { prev[j] = j; }
        for (i = 1; i <= a.length; i++) {
            cur[0] = i;
            var best = cur[0];
            for (j = 1; j <= b.length; j++) {
                cur[j] = Math.min(
                    prev[j] + 1,
                    cur[j - 1] + 1,
                    prev[j - 1] + (a.charAt(i - 1) === b.charAt(j - 1) ? 0 : 1)
                );
                if (cur[j] < best) { best = cur[j]; }
            }
            if (best > max) { return false; }
            prev = cur.slice();
        }
        return prev[b.length] <= max;
    }

    /*
     * Ordered by how sure we are:
     *   1. identical once punctuation is gone (Sherwin-Williams / Sherwin Williams)
     *   2. one name is the start of the other, 4+ characters in (Sherwin / SherwinWilliams)
     *   3. a typo, 5+ characters, one or two letters out (Menards / Menard)
     * Under 3 characters typed, nothing is offered: every short string is
     * close to something and a suggestion on every keystroke is noise.
     */
    function findMatch(typed, vendors) {
        var t = loose(typed);
        if (t.length < 3) { return null; }
        var i, v;
        for (i = 0; i < vendors.length; i++) {
            v = vendors[i];
            if (v.loose && v.loose === t) {
                // Already the same identity once punctuation is ignored. Only
                // worth offering when the SPELLING differs from what is typed.
                return (String(typed).trim() === v.label) ? null : v;
            }
        }
        for (i = 0; i < vendors.length; i++) {
            v = vendors[i];
            if (!v.loose) { continue; }
            var short = t.length < v.loose.length ? t : v.loose;
            var long = t.length < v.loose.length ? v.loose : t;
            if (short.length >= 4 && long.indexOf(short) === 0) { return v; }
        }
        for (i = 0; i < vendors.length; i++) {
            v = vendors[i];
            if (v.loose && t.length >= 5 && v.loose.length >= 5 && within(t, v.loose, 2)) { return v; }
        }
        return null;
    }

    function wire(cfg) {
        var sel = document.getElementById(cfg.select);
        var other = document.getElementById(cfg.other);
        if (!sel || !other || !cfg.vendors || !cfg.vendors.length) { return; }

        var tip = document.createElement('div');
        tip.className = 'po-vendor-tip';
        tip.hidden = true;
        other.parentNode.insertBefore(tip, other.nextSibling);

        var dismissed = {};
        var current = null;

        function render() {
            var typed = other.value || '';
            // Hidden field, or the painter is not adding a new vendor.
            if (other.offsetParent === null) { tip.hidden = true; return; }
            var m = findMatch(typed, cfg.vendors);
            if (!m || dismissed[m.label]) { tip.hidden = true; current = null; return; }
            current = m;
            tip.textContent = '';
            var q = document.createElement('span');
            var I18N = cfg.i18n || {};
            // "%s" marks where the vendor name goes in the translated sentence.
            var parts = (I18N.alreadyAs || 'Already on your books as %s. Use it?').split('%s');
            q.textContent = parts[0];
            var strong = document.createElement('strong');
            strong.textContent = m.label;
            q.appendChild(strong);
            q.appendChild(document.createTextNode(parts.length > 1 ? parts[1] : ''));
            var yes = document.createElement('button');
            yes.type = 'button';
            yes.className = 'po-vendor-tip-yes';
            yes.textContent = (I18N.useVendor || 'Use %s').replace('%s', m.label);
            var no = document.createElement('button');
            no.type = 'button';
            no.className = 'po-vendor-tip-no';
            no.textContent = (I18N.keepTyped || 'Keep what I typed');
            tip.appendChild(q);
            tip.appendChild(yes);
            tip.appendChild(no);
            tip.hidden = false;

            yes.addEventListener('click', function () {
                // Pick the existing option when the select already offers it,
                // so the form posts the known vendor rather than a new name.
                var matched = false;
                for (var i = 0; i < sel.options.length; i++) {
                    if (sel.options[i].value === m.label) { sel.selectedIndex = i; matched = true; break; }
                }
                if (matched) {
                    other.value = '';
                    other.style.display = 'none';
                } else {
                    other.value = m.label;
                }
                sel.dispatchEvent(new Event('change', { bubbles: true }));
                tip.hidden = true;
                current = null;
            });
            no.addEventListener('click', function () {
                dismissed[m.label] = true;
                tip.hidden = true;
                current = null;
            });
        }

        var t = null;
        other.addEventListener('input', function () {
            window.clearTimeout(t);
            t = window.setTimeout(render, 180);
        });
        other.addEventListener('blur', function () { window.setTimeout(render, 120); });
        sel.addEventListener('change', function () { window.setTimeout(render, 60); });
        if (other.value) { render(); }
    }

    function init() {
        var list = window.paintopsVendorSuggest || [];
        for (var i = 0; i < list.length; i++) { wire(list[i]); }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
