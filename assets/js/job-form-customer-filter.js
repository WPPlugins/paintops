/*
 * Type-to-filter for the "Select Existing Customer" dropdown.
 *
 * It filters the options ALREADY IN THE PAGE. There is no request, no
 * endpoint and no nonce, which is the point: a painter standing in a
 * driveway with one bar of signal can still find a customer.
 *
 * Options are removed and re-added rather than hidden. `option.hidden`
 * works in current desktop browsers but is not dependable inside a native
 * select on older mobile Safari, and this control has to be right on a
 * phone before anywhere else. Rebuilding from a kept array is boring and
 * works everywhere.
 */
(function () {
    'use strict';

    function init() {
        var sel   = document.getElementById('existingCustomerPicker');
        var input = document.getElementById('existingCustomerFilter');
        var count = document.getElementById('existingCustomerCount');
        if (!sel || !input) { return; }

        // Rendered hidden so a no-JS page never shows a box that does
        // nothing. We are the JS, so it can come out now.
        input.hidden = false;

        // Snapshot every option once, before anything is filtered.
        // The placeholder (value "") and "+ New Customer" are pinned: they
        // are actions, not customers, so no search term should remove them.
        var all = [];
        var pinnedTop = null;
        var pinnedBottom = null;
        for (var i = 0; i < sel.options.length; i++) {
            var o = sel.options[i];
            if (o.value === '') { pinnedTop = o; continue; }
            if (o.value === '__new__') { pinnedBottom = o; continue; }
            all.push({ value: o.value, label: o.textContent, hay: o.textContent.toLowerCase() });
        }
        var total = all.length;

        // Every word must appear somewhere in the label, in any order, so
        // "main dana" finds "Dana Reyes, 88 Main St". Matching the whole
        // typed string in order would fail that, and typing a name plus a
        // street is exactly how someone narrows a list of namesakes.
        function matches(hay, words) {
            for (var w = 0; w < words.length; w++) {
                if (hay.indexOf(words[w]) === -1) { return false; }
            }
            return true;
        }

        function render() {
            var q = input.value.toLowerCase().trim();
            var words = q === '' ? [] : q.split(/\s+/);
            var keep = (words.length === 0) ? all : all.filter(function (c) { return matches(c.hay, words); });

            // Whatever is chosen stays selectable even when it does not
            // match, so typing after picking someone cannot silently
            // change who the form is about.
            var current = sel.value;
            if (current && current !== '__new__' && current !== '') {
                var present = keep.some(function (c) { return c.value === current; });
                if (!present) {
                    for (var k = 0; k < all.length; k++) {
                        if (all[k].value === current) { keep = [all[k]].concat(keep); break; }
                    }
                }
            }

            sel.textContent = '';
            if (pinnedTop) { sel.appendChild(pinnedTop); }
            keep.forEach(function (c) {
                var o = document.createElement('option');
                o.value = c.value;
                o.textContent = c.label;
                sel.appendChild(o);
            });
            if (pinnedBottom) { sel.appendChild(pinnedBottom); }
            sel.value = current;

            if (count) {
                if (words.length === 0) {
                    count.hidden = true;
                } else {
                    count.hidden = false;
                    count.textContent = keep.length === 0
                        ? 'No customer matches that. Clear the box, or use + New Customer.'
                        : (keep.length + ' of ' + total + (keep.length === 1 ? ' customer matches.' : ' customers match.'));
                }
            }
        }

        var t = null;
        input.addEventListener('input', function () {
            // Short debounce: rebuilding 500 options on every keystroke is
            // cheap but not free, and a phone keyboard fires fast.
            window.clearTimeout(t);
            t = window.setTimeout(render, 90);
        });
        // Enter in a search box would otherwise submit the whole job form.
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); window.clearTimeout(t); render(); }
        });
        // The native clear "x" on a search input fires 'search', not always 'input'.
        input.addEventListener('search', render);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
