/* Small static helpers for the quote/estimate builder form
 * (includes/estimates.php, ?csaction=create). Merged from the form's
 * several short inline script blocks, in original page order. All are
 * plain global function declarations referenced by onclick/onsubmit
 * attributes, so running from the footer is safe. */

function toggleFade(id) {
  const el = document.getElementById(id);
  if (!el) return;
  el.classList.toggle("show");
}

function toggleSection(id) {
    const el = document.getElementById(id);

    if (el.style.display === 'none') {
        el.style.display = 'block';
    } else {
        el.style.display = 'none';
    }
}

function fillTextareaFromSelect() {
  const select = document.getElementById("mySelect");
  const textarea = document.getElementById("estDetails");

  // put the selected value into textarea
  textarea.value = select.value;
}

/* TWO RICH-TEXT EDITORS ON THIS SCREEN SINCE 1.2.044: the Description of
 * Work (#quoteEditor) and Exclusions (#scopeNotesEditor). execCommand acts
 * on the current selection, so the toolbar has to put the caret back in the
 * right box: this used to hardcode #quoteEditor, which would have applied
 * the Exclusions toolbar's Bold to the description. The Exclusions buttons
 * name their target explicitly rather than trusting focus, because clicking
 * a button can move focus before the command runs. */
function formatText(command, value = null, targetId = null) {
  var el = document.getElementById(targetId || 'quoteEditor');
  if (el) { el.focus(); }
  document.execCommand(command, false, value);
  if (el) { el.focus(); }
}

/* Both contenteditables hand their HTML to the hidden field that actually
 * posts. Guarded: Exclusions only renders when the screen has it. */
function syncEditor() {
  var d = document.getElementById('estDetails');
  var q = document.getElementById('quoteEditor');
  if (d && q) { d.value = q.innerHTML; }
  var s = document.getElementById('scopeNotes');
  var se = document.getElementById('scopeNotesEditor');
  if (s && se) { s.value = se.innerHTML; }
}

function paintopsRevealNextSupplyRow() {
	for (var n = 6; n <= 20; n++) {
		var row = document.getElementById('supplyRow' + n);
		if (row && row.style.display === 'none') {
			row.style.display = '';
			var d = document.getElementById('supplyDesc' + n);
			if (d) d.focus();
			return;
		}
	}
	window.alert('Maximum of 20 line items reached.');
}
