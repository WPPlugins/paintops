/*
 * Keep an open "(i)" tooltip inside the window.
 *
 * The bubble is absolutely positioned against its icon and anchored to the
 * icon's left edge, which is right for the common case: these icons follow
 * a label at the left of a form and the bubble grows into empty space. It
 * is wrong wherever an icon sits near the right edge. The Color Visualizer
 * puts two of them in its right-hand rail, at x=1090 and x=1098 on a 1280px
 * window, so a 260px bubble reached 1350 and 1358 and the last words were
 * off the screen. Measured, not guessed.
 *
 * No CSS can fix that, because no CSS expression knows how much room is
 * left to the right of an arbitrary element. So this measures the bubble
 * once, as it opens, and pulls it back by exactly the overflow.
 *
 * Below 600px it does nothing: the stylesheet already turns the bubble into
 * a fixed sheet across the bottom of the screen, which cannot overflow, and
 * an inline left offset would fight it.
 */
(function () {
    'use strict';

    var GUTTER = 12;

    function place(tip) {
        var bubble = tip.querySelector('.paintops-tooltip-text');
        if (!bubble) { return; }
        if (window.matchMedia && window.matchMedia('(max-width: 600px)').matches) {
            bubble.style.left = '';
            return;
        }
        // Clear any previous nudge before measuring, or each open would
        // shift the bubble further from the last one's correction.
        bubble.style.left = '';
        // The bubble is display:none until the :hover/:focus rule applies.
        // A frame later it has a box to measure.
        window.requestAnimationFrame(function () {
            var r = bubble.getBoundingClientRect();
            if (!r.width) { return; }
            var vw = document.documentElement.clientWidth;
            var shift = 0;
            if (r.right > vw - GUTTER) { shift = r.right - (vw - GUTTER); }
            // Never push the left edge off in the course of fixing the
            // right: a bubble wider than the window keeps its left edge and
            // the stylesheet's max-width keeps it readable.
            if (r.left - shift < GUTTER) { shift = r.left - GUTTER; }
            bubble.style.left = shift > 0 ? (-shift) + 'px' : '';
        });
    }

    function init() {
        // Delegated, so tooltips rendered later (the Visualizer rewrites its
        // mode note at runtime) are covered without re-binding.
        document.addEventListener('mouseover', function (e) {
            var tip = e.target.closest && e.target.closest('.paintops-tooltip');
            if (tip) { place(tip); }
        });
        document.addEventListener('focusin', function (e) {
            var tip = e.target.closest && e.target.closest('.paintops-tooltip');
            if (tip) { place(tip); }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
