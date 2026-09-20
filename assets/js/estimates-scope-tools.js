/* Exclusions scanner + situational-clause and scope-component checkbox
 * wiring for the quote builder (includes/estimates.php). Reads page
 * config attached via wp_add_inline_script: paintopsScopeTerms, an
 * array of {term, disclaimer} objects. */
(function() {
    var scopeTerms = window.paintopsScopeTerms || [];
    var suggestBox = document.getElementById('scopeSuggestions');
    var quoteEditorEl = document.getElementById('quoteEditor');

    /*
     * EXCLUSIONS IS A CONTENTEDITABLE SINCE 1.2.044, NOT A TEXTAREA.
     *
     * Everything below used to read and write scopeNotesField.value and
     * join clauses with "\n\n". In HTML a newline renders as a single
     * space, so that would have run two disclaimers together into one
     * paragraph on the customer's quote. These four helpers are the only
     * place that knows the field is HTML; the rest of the file reads the
     * same as it did.
     *
     * #scopeNotes is still in the page as a hidden <textarea>: it is what
     * actually posts, filled from the editor by syncEditor() on submit.
     * Never write clause text to it directly, or the submit will overwrite
     * whatever you wrote.
     */
    var scopeEditorEl = document.getElementById('scopeNotesEditor');

    function exclEsc(t) {
        var d = document.createElement('div');
        d.textContent = t;
        return d.innerHTML;
    }
    // What the field SAYS, tags stripped, for "does it already contain".
    function exclText() {
        return scopeEditorEl ? (scopeEditorEl.innerText || scopeEditorEl.textContent || '') : '';
    }
    function exclHas(disclaimer) {
        if (!disclaimer) { return false; }
        return exclText().indexOf(disclaimer) !== -1;
    }
    function exclAdd(disclaimer) {
        if (!scopeEditorEl || !disclaimer || exclHas(disclaimer)) { return; }
        var block = '<p>' + exclEsc(disclaimer) + '</p>';
        var cur = scopeEditorEl.innerHTML.trim();
        // A cleared contenteditable is "<br>" or "<div><br></div>", not "".
        var blank = (cur === '' || cur === '<br>' || /^<div>\s*<br>\s*<\/div>$/i.test(cur));
        scopeEditorEl.innerHTML = blank ? block : (cur + block);
    }
    function exclRemove(disclaimer) {
        if (!scopeEditorEl || !disclaimer) { return; }
        var esc = exclEsc(disclaimer);
        var html = scopeEditorEl.innerHTML;
        // Drop the whole wrapping block when the clause is the only thing
        // in it, so removing a clause does not leave an empty paragraph.
        html = html.split('<p>' + esc + '</p>').join('');
        html = html.split('<div>' + esc + '</div>').join('');
        html = html.split(esc).join('');
        html = html.split(disclaimer).join('');
        html = html.replace(/<p>\s*(<br\s*\/?>)?\s*<\/p>/gi, '')
                   .replace(/<div>\s*(<br\s*\/?>)?\s*<\/div>/gi, '')
                   .replace(/(\s*<br\s*\/?>\s*)+$/i, '')
                   .trim();
        scopeEditorEl.innerHTML = html;
    }

    function renderSuggestions() {
        if (!suggestBox || !scopeEditorEl || !quoteEditorEl) return;
        var text = quoteEditorEl.innerText.toLowerCase();
        var matches = scopeTerms.filter(function(t) {
            return t.term && text.indexOf(t.term.toLowerCase()) !== -1 && !exclHas(t.disclaimer);
        });

        if (!matches.length) {
            suggestBox.innerHTML = '';
            suggestBox.style.display = 'none';
            return;
        }

        suggestBox.style.display = 'block';
        var html = '<div style="background:var(--po-tile-bg,#fff8e5);color:var(--po-text,#111);border:1px solid var(--po-card-border,#f0d99b);border-radius:6px;padding:10px 14px;margin:6px 0;">';
        html += '<strong>Possible scope wording to clarify:</strong>';
        matches.forEach(function(t, i) {
            html += '<div style="margin-top:6px;"><em>&ldquo;' + t.term + '&rdquo;</em> - <button type="button" class="button button-small scope-add-btn" data-index="' + i + '">+ Add disclaimer</button></div>';
        });
        html += '</div>';
        suggestBox.innerHTML = html;

        suggestBox.querySelectorAll('.scope-add-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var match = matches[parseInt(btn.getAttribute('data-index'), 10)];
                if (!match) return;
                exclAdd(match.disclaimer);
                renderSuggestions();
            });
        });
    }

    if (quoteEditorEl) {
        quoteEditorEl.addEventListener('input', renderSuggestions);
        renderSuggestions();
    }

    document.querySelectorAll('.scope-situational-check').forEach(function(cb) {
        cb.addEventListener('change', function() {
            if (!scopeEditorEl) return;
            var disclaimer = cb.getAttribute('data-disclaimer');
            if (!disclaimer) return;
            if (cb.checked) { exclAdd(disclaimer); } else { exclRemove(disclaimer); }
            renderSuggestions();
        });
    });

    // Scope wording helper drawer, same checkbox interaction as the Situational
    // Clauses above, but it inserts into the Description of Work editor
    // (quoteEditorEl's HTML) instead of the Exclusions textarea, since
    // this checklist is about what IS included, not what isn't.
    document.querySelectorAll('.scope-component-check').forEach(function(cb) {
        cb.addEventListener('change', function() {
            if (!quoteEditorEl) return;
            var scopeText = cb.getAttribute('data-scope-text');
            if (!scopeText) return;
            // Compare/insert the HTML-ENCODED form (2026-07-22 audit): the
            // editor's innerHTML reads "&" back as "&amp;", so raw-text
            // matching failed to untick/remove any component containing
            // &, <, or > and duplicated it on re-tick.
            var scopeEncDiv = document.createElement('div');
            scopeEncDiv.textContent = scopeText;
            var scopeHtml = scopeEncDiv.innerHTML;
            if (cb.checked) {
                if (quoteEditorEl.innerHTML.indexOf(scopeHtml) === -1 && quoteEditorEl.innerHTML.indexOf(scopeText) === -1) {
                    quoteEditorEl.innerHTML = quoteEditorEl.innerHTML.trim() === '' ? scopeHtml : (quoteEditorEl.innerHTML + '<br><br>' + scopeHtml);
                }
            } else {
                // The trailing-<br> strip is new (2026-09-20). Removing the last
                // inserted line left the <br><br> that had separated it, so
                // unticking everything still printed a blank line at the foot
                // of the customer's description. .trim() does not touch tags.
                quoteEditorEl.innerHTML = quoteEditorEl.innerHTML.split(scopeHtml).join('').split(scopeText).join('').replace(/(<br>\s*){3,}/g, '<br><br>').replace(/(\s*<br\s*\/?>\s*)+$/i, '').trim();
            }
            cb.closest('.paintops-situational-chip').classList.toggle('checked', cb.checked);
            renderSuggestions();
            scopeEcho(cb.checked, cb.parentNode.textContent.trim());
        });
    });

    /*
     * Say what just happened, because the field is no longer on screen.
     *
     * The helper moved BELOW the Description of Work (Mike 2026-09-20), so
     * ticking a box now changes text the painter has scrolled past and gets
     * no feedback at all: the checkbox ticks and, as far as the eye can
     * tell, nothing else occurs. This prints one line under the chips
     * naming the component and where it went. WITHOUT THIS, THE HELPER IN
     * ITS NEW POSITION IS A CONTROL WITH NO VISIBLE EFFECT.
     */
    var scopeEchoTimer = null;
    function scopeEcho(added, label) {
        var host = document.getElementById('scopeHelperEcho');
        if (!host) { return; }
        // The helper lives INSIDE the field now (2026-09-20), so "above" is
        // wrong and, more to the point, unnecessary: the box is right there
        // under the panel. The line is kept because it still confirms which
        // line was inserted, which a long standard paragraph does not make
        // obvious at a glance.
        host.textContent = (added ? 'Added "' : 'Removed "') + label + (added ? '" below.' : '" from the box below.');
        host.hidden = false;
        window.clearTimeout(scopeEchoTimer);
        scopeEchoTimer = window.setTimeout(function () { host.hidden = true; }, 6000);
    }
})();
