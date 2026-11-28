(function(){
    // Sidebar app-shell: mobile off-canvas toggle. The sidebar is always in
    // the DOM; under 900px it slides in when .po-shell has .is-open. The top
    // bar's menu button and the backdrop toggle it; navigating closes it.
    var shell = document.querySelector('.po-shell');
    if (!shell) { return; }
    var toggle = document.getElementById('poSideToggle');
    var backdrop = document.getElementById('poShellBackdrop');

    function open(){ shell.classList.add('is-open'); if (backdrop) { backdrop.hidden = false; } }
    function close(){ shell.classList.remove('is-open'); }

    if (toggle) {
        toggle.addEventListener('click', function(e){
            e.preventDefault();
            if (shell.classList.contains('is-open')) { close(); } else { open(); }
        });
    }
    if (backdrop) { backdrop.addEventListener('click', close); }

    // Close when a sidebar link is tapped (so the page navigates cleanly).
    var side = document.getElementById('poSide');
    if (side) {
        side.addEventListener('click', function(e){
            var a = e.target.closest ? e.target.closest('a') : null;
            if (a) { close(); }
        });
    }

    // Close on Escape.
    document.addEventListener('keydown', function(e){ if (e.key === 'Escape') { close(); } });

    // "Page Settings" in the sidebar foot (Mike 2026-10-28): the two
    // per-person switches fold under it. Collapsed by default; the choice
    // is remembered in localStorage so the reload a switch causes keeps
    // the fold where the person left it. Storage may be unavailable
    // (private mode); then it simply starts collapsed each time.
    var prefsToggle = document.getElementById('poSidePrefsToggle');
    var prefs = document.getElementById('poSidePrefs');
    if (prefsToggle && prefs) {
        var KEY = 'paintopsSidePrefs';
        function setPrefs(open){
            prefs.hidden = !open;
            prefsToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            try { window.localStorage.setItem(KEY, open ? 'open' : 'closed'); } catch (err) { /* no storage */ }
        }
        var remembered = null;
        try { remembered = window.localStorage.getItem(KEY); } catch (err) { remembered = null; }
        if (remembered === 'open') { prefs.hidden = false; prefsToggle.setAttribute('aria-expanded', 'true'); }
        prefsToggle.addEventListener('click', function(e){
            e.preventDefault();
            setPrefs(prefs.hidden);
        });
    }
})();
