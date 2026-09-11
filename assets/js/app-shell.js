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
})();
