/*
 * Keep the Quote Tools drawer open when something inside it needs to be seen.
 *
 * Every calculator's modal is markup inside the drawer. A closed <details>
 * hides its contents, so a modal carrying .show inside a closed drawer is
 * flagged open and renders nothing: the painter clicks Calculate, the page
 * reloads with the answer, and the answer is invisible.
 *
 * estimates.php already opens the drawer server side when the URL says a
 * calculator is reopening. This is the second line of defense for the cases
 * the URL cannot describe: a modal opened by some other path, or a future
 * calculator that reopens itself by its own means.
 */
(function () {
    'use strict';

    function ensureOpen() {
        var drawer = document.querySelector('.po-quote-tools');
        if (!drawer || drawer.open) { return; }
        if (drawer.querySelector('.paintops-modal-overlay.show')) {
            drawer.open = true;
        }
    }

    function init() {
        ensureOpen();

        // A calculator can be opened from a link inside the drawer while the
        // drawer is open, and the painter can then close the drawer with the
        // modal still up, which leaves a shown modal with nothing to render
        // in. Watch for that and reopen.
        var drawer = document.querySelector('.po-quote-tools');
        if (!drawer) { return; }
        drawer.addEventListener('toggle', function () {
            if (!drawer.open && drawer.querySelector('.paintops-modal-overlay.show')) {
                drawer.open = true;
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
