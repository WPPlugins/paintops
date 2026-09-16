    (function() {
        var pillsWrap = document.getElementById('followupTypePills');
        var hiddenType = document.getElementById('followupVisitType');
        var billableBox = document.getElementById('followupBillable');
        var billableSection = document.getElementById('followupBillableSection');
        var addonNote = document.getElementById('followupAddonNote');
        var priceRow = document.getElementById('followupPriceRow');
        var typeNotes = document.querySelectorAll('.followup-type-note');

        function show(el, on) { if (el) { el.style.display = on ? '' : 'none'; } }

        // Price row shows whenever billable is checked (it is auto-checked and
        // its checkbox hidden for Add-On Work).
        function syncPriceRow() {
            show(priceRow, !!(billableBox && billableBox.checked));
        }

        // Show/hide the billable + price fields based on the chosen Visit Type
        // (Mike 2026-09-12). Add-On Work is always billable, so its checkbox is
        // hidden, billable is forced on, and the price field shows directly.
        // Callback / Punch List are usually warranty/free, so the billable
        // checkbox is shown (unchecked by default) and the price only appears
        // if the owner ticks it.
        function applyType(type) {
            // Only the chosen visit type's explanation stays on screen.
            for (var i = 0; i < typeNotes.length; i++) {
                show(typeNotes[i], typeNotes[i].getAttribute('data-type') === type);
            }

            var isAddon = (type === 'addon');
            if (isAddon) {
                if (billableBox) { billableBox.checked = true; }
                show(billableSection, false);
                show(addonNote, true);
            } else {
                if (billableBox) { billableBox.checked = false; }
                show(billableSection, true);
                show(addonNote, false);
            }
            syncPriceRow();
        }

        if (billableBox) { billableBox.addEventListener('change', syncPriceRow); }

        if (pillsWrap && hiddenType) {
            pillsWrap.addEventListener('click', function(e) {
                var pill = e.target.closest('.paintops-status-pill');
                if (!pill) { return; }
                pillsWrap.querySelectorAll('.paintops-status-pill').forEach(function(p) { p.classList.remove('active'); });
                pill.classList.add('active');
                hiddenType.value = pill.getAttribute('data-value');
                applyType(hiddenType.value);
            });
        }

        // Initialize to the default selection (Callback is active on load).
        applyType(hiddenType ? hiddenType.value : 'callback');

        var dateField = document.getElementById('followupDate');
        if (dateField) {
            dateField.addEventListener('change', function() {
                var parts = this.value.split('-');
                if (parts.length !== 3) { return; }
                document.getElementById('fpyear').value = parseInt(parts[0], 10);
                document.getElementById('fpmonth').value = parseInt(parts[1], 10);
                document.getElementById('fpday').value = parseInt(parts[2], 10);
            });
        }
    })();
