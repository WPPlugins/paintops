(function () {
    // Type-to-filter over the job list inside the Job Cost accordion.
    // Lifted out of an inline <script> on 2026-09-20: the page's markup is
    // run through wp_kses() by its caller, and the allow-list has no script
    // element, so an inline tag would have been dropped without a word.
    var box = document.getElementById('frJobSearch');
    if (!box) { return; }
    box.addEventListener('input', function () {
        var q = this.value.toLowerCase();
        var rows = document.querySelectorAll('#frJobList .fr-job-row');
        for (var i = 0; i < rows.length; i++) {
            rows[i].style.display = rows[i].textContent.toLowerCase().indexOf(q) > -1 ? '' : 'none';
        }
    });
})();
