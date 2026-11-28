// LIKE-FOR-LIKE CHECK BEFORE ADDING (Mike and Codex, 2026-10-03). A
// calculator line claims an empty slot unless a slot already starts with
// its own tag ("Paint & Primer Materials ("), which is the only way it
// recognises its previous self. A paint line the estimator typed by hand
// ("Paint, 6 gal Duration") is not recognised, so importing the Materials
// calculator put a second paint line beside it and the quote carried paint
// twice. Now, before claiming an empty slot, the add looks for filled
// slots whose description shares a significant word with the new line
// (paint, primer, materials, baseboards, cabinet...). When it finds any, a
// small chooser asks: add as a new line, or replace one of those. After
// the add, each changed row is highlighted and a one-line summary under
// the card says exactly what was added or replaced, with the old text and
// amount for a replaced line. No candidates: the add is as before.
var PAINTOPS_CALC_STOPWORDS={'cost':1,'prep':1,'and':1,'the':1,'with':1,'for':1,'per':1,'sq':1,'ft':1,'linear':1,'feet':1,'gal':1,'gallons':1,'liters':1,'coats':1,'coat':1};
function paintopsCalcKeywords(item){
var base=(item.tag||item.desc||'').replace(/\(.*$/,'');
var words=base.toLowerCase().replace(/[^a-z& ]/g,' ').split(/\s+/).filter(function(w){return w.length>3&&!PAINTOPS_CALC_STOPWORDS[w];});
// "Painting" and "paint" should meet: compare on a 5-letter stem.
return words.map(function(w){return w.replace(/ing$|s$/,'').slice(0,5);});
}
function paintopsCalcCandidates(item){
var keys=paintopsCalcKeywords(item);var out=[];
if(!keys.length){return out;}
for(var n=1;n<=20;n++){
var d=document.getElementById('supplyDesc'+n);var c=document.getElementById('supplyCost'+n);
if(!d||!c){continue;}
var desc=d.value.trim();if(desc===''){continue;}
if(item.tag&&desc.indexOf(item.tag)===0){continue;} // its own previous line: the tag match handles that
var low=desc.toLowerCase();
var hit=keys.some(function(k){return low.indexOf(k)!==-1;});
if(hit){out.push({slot:n,desc:desc,cost:c.value});}
}
return out;
}
function paintopsCalcMoney(v){var n=parseFloat(v);if(isNaN(n)){return '';}return n.toLocaleString(undefined,{minimumFractionDigits:0,maximumFractionDigits:2});}
// Shows the chooser for every item that has look-alike lines, collects a
// decision per item ({slot:n} to replace, or null to add), then calls
// done(decisions). Items with no candidates are decided as "add" silently.
function paintopsCalcChoose(items,done){
var pending=[];
items.forEach(function(item,i){var cands=paintopsCalcCandidates(item);if(cands.length){pending.push({index:i,item:item,cands:cands});}});
var decisions=items.map(function(){return null;});
if(!pending.length){done(decisions);return;}
var wrap=document.createElement('div');wrap.className='po-calc-choose';
var box=document.createElement('div');box.className='po-calc-choose-box';
var h=document.createElement('h3');h.textContent='This quote already has a similar line';box.appendChild(h);
var intro=document.createElement('p');intro.className='po-calc-choose-intro';intro.textContent='Pick what to do with each calculated line so nothing is counted twice.';box.appendChild(intro);
pending.forEach(function(pItem,k){
var fs=document.createElement('fieldset');fs.className='po-calc-choose-item';
var lg=document.createElement('legend');lg.textContent='New line: '+pItem.item.desc+(pItem.item.cost!==undefined?' ('+paintopsCalcMoney(pItem.item.cost)+')':'');fs.appendChild(lg);
var name='po-calc-choice-'+k;
function opt(value,label,checked){var l=document.createElement('label');var r=document.createElement('input');r.type='radio';r.name=name;r.value=value;r.checked=!!checked;l.appendChild(r);l.appendChild(document.createTextNode(' '+label));fs.appendChild(l);}
opt('add','Add as a new line (keep the existing line too)',true);
pItem.cands.forEach(function(c){opt('replace:'+c.slot,'Replace line '+c.slot+': '+c.desc+(c.cost!==''?' ('+paintopsCalcMoney(c.cost)+')':''));});
box.appendChild(fs);
});
var row=document.createElement('p');row.className='po-calc-choose-actions';
var go=document.createElement('button');go.type='button';go.className='paintops-btn paintops-btn-primary';go.textContent='Continue';
var cancel=document.createElement('button');cancel.type='button';cancel.className='paintops-btn paintops-btn-secondary';cancel.textContent='Cancel';
row.appendChild(go);row.appendChild(cancel);box.appendChild(row);wrap.appendChild(box);document.body.appendChild(wrap);
cancel.addEventListener('click',function(){wrap.remove();});
go.addEventListener('click',function(){
pending.forEach(function(pItem,k){var sel=box.querySelector('input[name="po-calc-choice-'+k+'"]:checked');var v=sel?sel.value:'add';if(v.indexOf('replace:')===0){decisions[pItem.index]={slot:parseInt(v.slice(8),10)};}});
wrap.remove();done(decisions);
});
}
function paintopsCalcReport(changes){
var card=document.querySelector('.paintops-itemize-card');if(!card||!changes.length){return;}
var old=document.getElementById('poCalcChangeReport');if(old){old.remove();}
var rep=document.createElement('div');rep.id='poCalcChangeReport';rep.className='po-calc-change-report';
var ul=document.createElement('ul');
changes.forEach(function(ch){var li=document.createElement('li');
if(ch.kind==='replaced'){li.textContent='Replaced line '+ch.slot+': "'+ch.oldDesc+'"'+(ch.oldCost!==''?' ('+paintopsCalcMoney(ch.oldCost)+')':'')+' is now "'+ch.desc+'" ('+paintopsCalcMoney(ch.cost)+').';}
else if(ch.kind==='updated'){li.textContent='Updated line '+ch.slot+': "'+ch.desc+'" ('+paintopsCalcMoney(ch.cost)+').';}
else{li.textContent='Added line '+ch.slot+': "'+ch.desc+'" ('+paintopsCalcMoney(ch.cost)+').';}
ul.appendChild(li);});
rep.appendChild(ul);
var note=document.createElement('p');note.textContent='Review the lines, then save the quote.';rep.appendChild(note);
card.insertAdjacentElement('afterend',rep);
changes.forEach(function(ch){var r=document.getElementById('supplyRow'+ch.slot);if(r){r.classList.add('po-calc-row-changed');setTimeout(function(){r.classList.remove('po-calc-row-changed');},6000);}});
}
function paintopsAddCalcToQuote(items, panelId, decisions){
decisions=decisions||items.map(function(){return null;});
var claimed=[];
var skipped=0;
var changes=[];
items.forEach(function(item, idx){
var decision=decisions[idx];
if(decision&&decision.slot){
var rd=document.getElementById('supplyDesc'+decision.slot);var rc=document.getElementById('supplyCost'+decision.slot);
if(rd&&rc&&claimed.indexOf(decision.slot)===-1){
claimed.push(decision.slot);
changes.push({kind:'replaced',slot:decision.slot,oldDesc:rd.value,oldCost:rc.value,desc:item.desc,cost:item.cost});
rd.value=item.desc;rc.value=item.cost;rc.dispatchEvent(new Event('input',{bubbles:true}));
return;
}
}
var slot=null;
// An item can name a specific slot to always claim (currently
// just Labor Days, forcing slot 1) instead of searching, slot
// 1 is pre-filled by estimates.php itself with a default
// crew-based labor guess before any calculator ever runs (see
// $reqWorkersDesc/$totalLaborSuggested there), so it's neither
// empty nor tag-matched by any calculator's own previous entry.
// Without this, a calculator whose whole job IS computing Total
// Labor Cost would skip right past slot 1 (reading as "already
// occupied by something else") and leave that stale default
// sitting there untouched.
if(item.forceSlot){slot=item.forceSlot;
// Even a forced slot has to respect what's already been claimed
// THIS SAME batch, without this, if some other item's own
// tag/empty search already grabbed this exact slot earlier in
// this forEach (see the isEmpty check below skipping slot 1 for
// everyone but Labor Days now, but this stays as a second line
// of defense), a forceSlot item would silently stomp over it
// with no warning instead of at least landing in skipped/alert.
if(claimed.indexOf(slot)!==-1){slot=null;}
}
// The itemize card has 20 slots total: 1-5 always visible, 6-20
// rendered but hidden (display:none) until something needs them
// (see the "+ Add Line" button and the 15-row loop in
// estimates.php). Slots past 5 still exist in the DOM either way,
// so the tag-match/empty-slot search below works on them exactly
// like slots 1-5, claiming one just also has to un-hide its row.
if(slot===null){
for(var n=1;n<=20;n++){
if(claimed.indexOf(n)!==-1){continue;}
var dd=document.getElementById('supplyDesc'+n);
if(dd&&item.tag&&dd.value.indexOf(item.tag)===0){slot=n;break;}
}
if(slot===null){
// Starts at slot 2, not 1, slot 1 is reserved for whichever
// item explicitly claims it via forceSlot (currently just Labor
// Days). Before this, any calculator's plain empty-slot search
// could land in slot 1 whenever the job's default labor line
// happened to be blank (e.g. 0 estimated days), fine on its
// own, but the FIRST TIME Labor Days was then also calculated
// and added, its forceSlot claim doesn't check what's already
// there (see above) and would silently overwrite whatever had
// landed in slot 1, with no warning. That's what made Cabinet &
// Trim's numbers seem to need adding twice, the first add
// "worked" (landed in slot 1) and then got quietly wiped out.
for(var m=2;m<=20;m++){
if(claimed.indexOf(m)!==-1){continue;}
var d2=document.getElementById('supplyDesc'+m);var c2=document.getElementById('supplyCost'+m);
if(!d2||!c2){continue;}
var costVal=parseFloat(c2.value);
var isEmpty=d2.value.trim()===''&&(!c2.value||isNaN(costVal)||costVal===0);
if(isEmpty){slot=m;break;}
}
}
}
if(slot===null){skipped++;return;}
claimed.push(slot);
var row=document.getElementById('supplyRow'+slot);if(row){row.style.display='';}
var d=document.getElementById('supplyDesc'+slot);var c=document.getElementById('supplyCost'+slot);
var wasTagMatch=!!(d&&item.tag&&d.value.indexOf(item.tag)===0&&d.value.trim()!=='');
if(d){d.value=item.desc;}
if(c){c.value=item.cost;c.dispatchEvent(new Event('input',{bubbles:true}));}
changes.push({kind:wasTagMatch?'updated':'added',slot:slot,desc:item.desc,cost:item.cost});
});
paintopsCalcReport(changes);
var box=document.getElementById('quote1');if(box){box.style.display='block';}
// The card's header twisty reads .is-open on the card, and opening the
// panel from out here has to set it too, or the arrow points the wrong
// way at a panel this code just opened.
var oc=document.querySelector('.paintops-itemize-card');if(oc){oc.classList.add('is-open');}
var panel=document.getElementById(panelId);if(panel){panel.classList.remove('show');}
var card=document.querySelector('.paintops-itemize-card');if(card&&card.scrollIntoView){card.scrollIntoView({behavior:'smooth',block:'center'});}
if(skipped>0){window.alert(skipped+' item(s) didn\'t fit, the itemized Supply Cost fields are already full. Add the rest by hand, or clear a slot and click again.');}
}
// Every calculator's own "Add These Numbers to Quote" button
// calls THIS function directly (not paintopsAddCalcToQuote()
// with just its own items), there's no separate "Add ALL"
// button anymore; clicking any one calculator's button adds
// every calculator's numbers at once. Reads from every
// .paintops-calc-items-holder[data-calc-items] element on the
// page (that class/attribute lives on each calculator's own
// button, see e.g. paintops_render_paint_sqft_calculator()),
// including ones whose modal is currently closed (display:none
// doesn't remove an element from the DOM, so querySelectorAll
// still finds it), that's what makes this genuinely "add
// everything I've calculated so far" regardless of which
// button was actually clicked.
// ONE CALCULATOR AT A TIME (2026-10-01). The green button under each
// calculator's results adds THAT calculator's numbers only. Until 1.2.071
// it called paintopsAddAllCalcToQuote() below, which gathered every
// calculator's holder on the page, including a calculator the estimator
// had calculated once with its starter defaults and never touched again
// (the results of a used panel ride forward in calc_used_panels across
// later submits). Codex's walk-through: a 16 x 14 room costed in the
// Materials calculator, then one click added Interior Painting at 1,239
// sq ft and Baseboards at 600 linear feet from the Paint Sq Ft
// calculator's defaults, on a job with zero baseboards. Nothing the
// estimator typed produced those two lines. Reading the clicked button's
// own holder closes that door; a calculator's numbers can only reach the
// quote through its own button, under its own results.
function paintopsAddThisCalcToQuote(btn){
var items=[];
try{items=JSON.parse(btn.getAttribute('data-calc-items'))||[];}catch(e){}
if(!Array.isArray(items)||items.length===0){window.alert('Calculate first, then add the numbers.');return;}
document.querySelectorAll('.paintops-modal-overlay.show').forEach(function(p){p.classList.remove('show');});
paintopsCalcChoose(items,function(decisions){paintopsAddCalcToQuote(items,null,decisions);});
}
// Kept for anything that still calls it; no button does since 1.2.071.
function paintopsAddAllCalcToQuote(){
var holders=document.querySelectorAll('.paintops-calc-items-holder[data-calc-items]');
var allItems=[];
holders.forEach(function(h){
try{
var items=JSON.parse(h.getAttribute('data-calc-items'));
if(Array.isArray(items)){allItems=allItems.concat(items);}
}catch(e){}
});
if(allItems.length===0){window.alert('Calculate at least one calculator first, then click Add ALL.');return;}
// Overlays close BEFORE the add, not after (2026-09-20). The add ends by
// smooth-scrolling the itemize card into view, and starting that scroll
// while a full-screen fixed overlay is still painted means the first
// frames of the animation happen behind it.
document.querySelectorAll('.paintops-modal-overlay.show').forEach(function(p){p.classList.remove('show');});
paintopsAddCalcToQuote(allItems,null);
}
// Every calculator now shares ONE <form method="get">
// (paintops_render_category_calculators()) that reloads the page
// to compute results server-side (see the file-level docblock in
// includes/trade-calculators.php). That form already replays the
// page's *other* params (job id, csaction, etc.) forward as hidden
// fields, this does the same thing for the one thing that's never
// in $_GET on its own: the itemize card's own live field values
// (which live in a separate POST form, for the actual "Save Quote"
// button). Right before the shared calc form submits, snapshot all
// 20 supplyDesc/supplyCost fields' current values into it as extra
// hidden inputs, so they ride along in its GET request and
// estimates.php can prefer them over whatever it would otherwise
// show (see the "isset($_GET['supplyDesc1'])" override there),
// that's what keeps a not-yet-saved "Add These Numbers to Quote"
// edit intact across a subsequent Calculate on a different
// section of the same shared form. Wired once via
// a flag on window regardless of how many times this shared
// script gets loaded, since addEventListener() isn't itself
// idempotent the way a repeated identical function declaration is.
if(!window.paintopsCalcSnapshotWired){
window.paintopsCalcSnapshotWired=true;
document.addEventListener('submit',function(e){
var f=e.target;
if(!f||!f.classList||!f.classList.contains('paintops-calc-form')){return;}
for(var n=1;n<=20;n++){
var d=document.getElementById('supplyDesc'+n);
var c=document.getElementById('supplyCost'+n);
if(d){var hd=document.createElement('input');hd.type='hidden';hd.name=(n<=5?('supplyDesc'+n):'supplyExtraDesc[]');hd.value=d.value;f.appendChild(hd);}
if(c){var hc=document.createElement('input');hc.type='hidden';hc.name=(n<=5?('supplyCost'+n):'supplyExtraCost[]');hc.value=c.value;f.appendChild(hc);}
}
},true);
}
