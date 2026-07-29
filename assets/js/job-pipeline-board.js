(function() {
    // Phones start with Completed collapsed; the operator's day is
    // Requests + Active. Desktop summaries are inert (CSS), so
    // this never affects the three-column layout.
    if (window.matchMedia && window.matchMedia('(max-width: 782px)').matches) {
        var comp = document.querySelector('.paintops-pipeline-column-completed');
        if (comp) { comp.removeAttribute('open'); }
    }
})();
