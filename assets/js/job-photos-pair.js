(function () {
    // Thumbnail tiles since 2026-10-01 (two radio groups, one per side).
    // Whatever photo is picked on one side becomes un-pickable on the
    // other, so the same photo can never be submitted as both Before and
    // After. The is-on / is-off classes carry the state for browsers
    // without :has().
    var form = document.getElementById('paintops-pair-existing-form');
    if (!form) { return; }
    var groups = { before: form.querySelector('.po-pair-grid[data-side="before"]'), after: form.querySelector('.po-pair-grid[data-side="after"]') };
    if (!groups.before || !groups.after) { return; }
    function paint(side) {
        var g = groups[side];
        Array.prototype.forEach.call(g.querySelectorAll('.po-pair-tile'), function (t) {
            var r = t.querySelector('input');
            t.classList.toggle('is-on', !!(r && r.checked));
            t.classList.toggle('is-off', !!(r && r.disabled));
        });
    }
    function sync(changedSide) {
        var otherSide = changedSide === 'before' ? 'after' : 'before';
        var chosen = groups[changedSide].querySelector('input:checked');
        var val = chosen ? chosen.value : '';
        Array.prototype.forEach.call(groups[otherSide].querySelectorAll('input'), function (r) {
            r.disabled = (val !== '' && r.value === val);
            if (r.disabled && r.checked) { r.checked = false; }
        });
        paint('before'); paint('after');
    }
    groups.before.addEventListener('change', function () { sync('before'); });
    groups.after.addEventListener('change', function () { sync('after'); });
    paint('before'); paint('after');
})();
