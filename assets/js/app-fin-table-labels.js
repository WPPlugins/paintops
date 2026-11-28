(function(){
    function run(){
        var tables = document.querySelectorAll('table.cs-fin-table, table.veh-table, .paintops-app-canvas-inner table.widefat');
        for (var t = 0; t < tables.length; t++) {
            var table = tables[t];
            var heads = [];
            var ths = table.querySelectorAll(':scope > thead > tr > th');
            for (var h = 0; h < ths.length; h++) { heads.push(ths[h].textContent.trim()); }
            if (!heads.length) { continue; }
            var rows = table.querySelectorAll(':scope > tbody > tr');
            for (var r = 0; r < rows.length; r++) {
                var idx = 0, cells = rows[r].children;
                for (var c = 0; c < cells.length; c++) {
                    var cell = cells[c];
                    if (cell.tagName !== 'TD') { continue; }
                    var span = cell.colSpan || 1;
                    if (span === 1 && heads[idx] && !cell.hasAttribute('data-label')) {
                        cell.setAttribute('data-label', heads[idx]);
                    }
                    idx += span;
                }
            }
            markNumericColumns(table, heads.length);
        }
    }

    /* Right-align the money and count columns (2026-09-13 visual pass).
       A column of currency read left-aligned is the clearest sign that a
       screen was not built by anyone who reads financial statements: the
       decimal points never line up, so the numbers cannot be compared by
       eye. Doing it here, in the pass that already walks every
       .cs-fin-table and .veh-table, means it applies to every table in the
       app without touching a single table's markup.

       A column qualifies only if it has body cells and EVERY non-empty one
       BEGINS with a figure: an optional sign, an optional currency symbol,
       then a digit. A cell may carry a qualifier after the figure, which is
       what the Estimate vs Actual table does ("$11,900.00 (no quote)",
       "$8,785.00 / 73.8%"); requiring the whole cell to be a bare number
       left those two money columns left-aligned beside a right-aligned
       Variance, which looked like an oversight rather than a rule. A cell
       that STARTS with a word (a metric name, a customer, a job title, a
       button) disqualifies the whole column, so a mixed column is still
       left alone rather than guessed at. */
    var NUM = /^[-+]?\s?[$£€]?\s?\d/;

    function markNumericColumns(table, colCount) {
        var rows = table.querySelectorAll(':scope > tbody > tr');
        if (!rows.length || !colCount) { return; }
        var seen = [], ok = [];
        for (var i = 0; i < colCount; i++) { seen[i] = 0; ok[i] = true; }
        for (var r = 0; r < rows.length; r++) {
            var cells = rows[r].children, idx = 0;
            for (var c = 0; c < cells.length; c++) {
                var cell = cells[c];
                if (cell.tagName !== 'TD') { continue; }
                var span = cell.colSpan || 1;
                if (span !== 1) { idx += span; continue; }
                if (idx < colCount) {
                    var txt = (cell.textContent || '').replace(/\u00a0/g, ' ').trim();
                    if (txt !== '' && txt !== '-' && txt !== '\u2014') {
                        seen[idx]++;
                        if (!NUM.test(txt)) { ok[idx] = false; }
                    }
                }
                idx += span;
            }
        }
        var ths = table.querySelectorAll(':scope > thead > tr > th');
        for (var col = 0; col < colCount; col++) {
            if (!ok[col] || seen[col] === 0) { continue; }
            if (ths[col]) { ths[col].classList.add('po-num'); }
            // Numeric cells are identifiers (money, counts, dates): keep browser
            // and plugin translators off them (2026-10-03, see paintops_nt()).

            for (var r2 = 0; r2 < rows.length; r2++) {
                var cs = rows[r2].children, k = 0;
                for (var c2 = 0; c2 < cs.length; c2++) {
                    if (cs[c2].tagName !== 'TD') { continue; }
                    var sp = cs[c2].colSpan || 1;
                    if (sp === 1 && k === col) { cs[c2].classList.add('po-num'); cs[c2].classList.add('notranslate'); cs[c2].setAttribute('translate', 'no'); }
                    k += sp;
                }
            }
        }
    }
    if (document.readyState !== 'loading') { run(); }
    else { document.addEventListener('DOMContentLoaded', run); }
})();
