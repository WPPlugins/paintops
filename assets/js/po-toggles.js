/* Shared show/hide toggle for the "More Actions" style drawers.
   A button carrying data-po-toggle="<panel id>" toggles that panel's
   .show class, swaps its .po-toggle-label between data-closed-label /
   data-open-label, and flips the .pv-more-chevron arrow. Replaces the
   old inline onclick handlers that rebuilt innerHTML.

   Panels that also carry .po-menu-overlay (the job-row Actions menus,
   Mike 2026-09-13) float ABOVE the page instead of expanding inline, so
   they behave like real menus: only one open at a time, and a click
   anywhere outside, or Escape, closes them. Panels WITHOUT that class are
   inline drawers and keep the original click-the-toggle-only behavior. */
(function () {
  function toggleFor(panel) {
    if (!panel || !panel.id) { return null; }
    return document.querySelector('[data-po-toggle="' + panel.id + '"]');
  }

  function paint(t, open) {
    if (!t) { return; }
    var label = t.querySelector('.po-toggle-label');
    var openLabel = t.getAttribute('data-open-label');
    var closedLabel = t.getAttribute('data-closed-label');
    if (label && openLabel && closedLabel) {
      label.textContent = open ? openLabel : closedLabel;
    }
    var chev = t.querySelector('.pv-more-chevron');
    if (chev) { chev.innerHTML = open ? '&#9652;' : '&#9662;'; }
    // These toggles are <button aria-expanded> since the 2026-09-13 audit
    // (B5), and aria-expanded now actually survives wp_kses (A2), so keep
    // it in step with the panel instead of leaving it stuck at "false".
    if (t.hasAttribute('aria-expanded')) {
      t.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
  }

  function closePanel(panel) {
    if (!panel || !panel.classList.contains('show')) { return; }
    panel.classList.remove('show');
    paint(toggleFor(panel), false);
  }

  function closeOverlays(except) {
    var open = document.querySelectorAll('.po-menu-overlay.show');
    for (var i = 0; i < open.length; i++) {
      if (open[i] !== except) { closePanel(open[i]); }
    }
  }

  document.addEventListener('click', function (e) {
    var t = e.target && e.target.closest ? e.target.closest('[data-po-toggle]') : null;
    if (!t) {
      // A click anywhere that is not a toggle and not inside an open
      // floating menu dismisses the floating menus.
      if (!(e.target && e.target.closest && e.target.closest('.po-menu-overlay'))) {
        closeOverlays(null);
      }
      return;
    }
    e.preventDefault();
    var panel = document.getElementById(t.getAttribute('data-po-toggle'));
    if (!panel) { return; }
    if (panel.classList.contains('po-menu-overlay')) {
      closeOverlays(panel);
    }
    paint(t, panel.classList.toggle('show'));
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' || e.key === 'Esc') { closeOverlays(null); }
  });
})();
