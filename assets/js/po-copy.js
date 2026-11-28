/* PaintClarity: copy to clipboard with an honest result (1.2.079).
 *
 * navigator.clipboard exists only in a secure context (https, or localhost).
 * On a plain-http site it is undefined, which used to leave two buttons
 * either silent or, worse, saying "Link copied" over an empty clipboard.
 * The old execCommand('copy') path still works on http in every browser, so
 * it is the fallback; if both fail, the text is shown in a read-only field,
 * selected, so it can be copied by hand.
 *
 * Two ways to use it:
 *   window.paintopsCopyText(text) -> Promise<boolean>
 *   <button data-po-copy="text to copy" data-po-copied="Link copied"
 *           data-po-copy-fail="Could not copy, select it below:">...</button>
 * The button's icon (a child element) is kept; only its text node changes.
 */
(function () {
  function legacyCopy(text) {
    try {
      var ta = document.createElement('textarea');
      ta.value = text;
      ta.setAttribute('readonly', '');
      ta.style.position = 'fixed';
      ta.style.top = '-1000px';
      ta.style.left = '0';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.focus();
      ta.select();
      ta.setSelectionRange(0, text.length);
      var ok = document.execCommand('copy');
      document.body.removeChild(ta);
      return !!ok;
    } catch (e) {
      return false;
    }
  }

  window.paintopsCopyText = function (text) {
    text = String(text == null ? '' : text);
    if (navigator.clipboard && navigator.clipboard.writeText) {
      return navigator.clipboard.writeText(text).then(function () { return true; }, function () { return legacyCopy(text); });
    }
    return Promise.resolve(legacyCopy(text));
  };

  function setLabel(el, label) {
    var kids = el.childNodes, last = null;
    for (var i = 0; i < kids.length; i++) { if (kids[i].nodeType === 3 && kids[i].nodeValue.trim()) { last = kids[i]; } }
    if (last) { last.nodeValue = label; } else { el.appendChild(document.createTextNode(label)); }
  }

  document.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('[data-po-copy]') : null;
    if (!btn) { return; }
    e.preventDefault();
    var text = btn.getAttribute('data-po-copy') || '';
    window.paintopsCopyText(text).then(function (ok) {
      if (ok) {
        setLabel(btn, btn.getAttribute('data-po-copied') || 'Copied');
        btn.setAttribute('data-po-copy-state', 'copied');
        return;
      }
      setLabel(btn, btn.getAttribute('data-po-copy-fail') || 'Could not copy. Select and copy it here:');
      btn.setAttribute('data-po-copy-state', 'failed');
      var field = btn.nextElementSibling;
      if (!field || !field.classList || !field.classList.contains('po-copy-fallback')) {
        field = document.createElement('input');
        field.type = 'text';
        field.readOnly = true;
        field.className = 'po-copy-fallback';
        field.setAttribute('aria-label', 'Text to copy');
        btn.parentNode.insertBefore(field, btn.nextSibling);
      }
      field.value = text;
      field.focus();
      field.select();
    });
  });
})();
