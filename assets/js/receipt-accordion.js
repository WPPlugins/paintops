(function () {
    // One receipt form open at a time on ?newReceipt=1.
    //
    // <details name="..."> already does this in current browsers, and where it
    // is supported this script never fires: the browser closes the other one
    // before the toggle event reaches us. This covers the browsers that ignore
    // the name attribute, where three open forms at once would put two sets of
    // money fields on screen with no way to tell which one you are filling in.
    //
    // Bound per element, because the toggle event does not bubble.
    var items = document.querySelectorAll('details.po-receipt-acc');
    if (!items.length) { return; }

    function closeOthers(me) {
        for (var i = 0; i < items.length; i++) {
            if (items[i] !== me && items[i].open) { items[i].open = false; }
        }
    }

    for (var i = 0; i < items.length; i++) {
        items[i].addEventListener('toggle', function () {
            if (this.open) { closeOthers(this); }
        });
    }
})();
