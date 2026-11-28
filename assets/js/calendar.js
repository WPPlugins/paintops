document.addEventListener('DOMContentLoaded', function () {
  var wrapper = document.querySelector('.calendar-wrapper');
  if (!wrapper) { return; }
  var listChosen = wrapper.classList.contains('calendar-view-list');
  var wide = window.innerWidth > 768;

  // The app's own sticky top bar (the shell's .po-topbar, or the classic
  // layout's sticky app bar). Its height is not a stylesheet constant, so
  // it is measured here: the stylesheet gets it as --po-cal-top so the
  // month bar of the chosen desktop list sticks under it (1.2.082), and
  // the phone's scroll below keeps the month bar out from under it.
  var topbar = document.querySelector('.po-topbar, .paintops-appbar.paintops-appbar-sticky');
  var topbarHeight = function () {
    if (!topbar) { return 0; }
    var pos = getComputedStyle(topbar).position;
    return (pos === 'sticky' || pos === 'fixed') ? Math.round(topbar.getBoundingClientRect().height) : 0;
  };
  if (listChosen) {
    var setTop = function () { wrapper.style.setProperty('--po-cal-top', topbarHeight() + 'px'); };
    setTop();
    window.addEventListener('resize', setTop);
  }

  // Bring today into view when the month is shown as a list: on a phone
  // (the list is the only layout there) and on a desktop that chose it.
  // Not right after a control on the page was used (the toggle, a crew
  // chip, the month arrows all carry their own query string): the person
  // is looking at what they just clicked and should not be carried away
  // from it. Smooth only when the browser is not asked to keep motion down.
  var qs = window.location.search || '';
  var justClicked = /[?&](cview|crew)=/.test(qs);
  var todayEl = document.getElementById('scrollToToday');
  if (!todayEl || justClicked || (wide && !listChosen)) { return; }
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var behavior = reduce ? 'auto' : 'smooth';

  if (wide) {
    // The chosen desktop list flows with the page: scroll-margin-top in
    // the stylesheet keeps today under the sticky month bar.
    todayEl.scrollIntoView({ behavior: behavior, block: 'start' });
    return;
  }

  // The phone keeps the month in its own scroll box with the month bar
  // stuck to the box's top edge. Two scrolls, each to a known place: the
  // page so the box's top edge sits just under the app's top bar (one
  // scrollIntoView used to park it behind that bar, month bar and all),
  // and the box so today's card sits just under the month bar.
  var box = todayEl.closest ? todayEl.closest('.calendar-mobile-scroll') : null;
  if (!box) { todayEl.scrollIntoView({ behavior: behavior, block: 'start' }); return; }
  var nav = box.querySelector('.calendar-nav');
  var pageTarget = Math.max(0, box.getBoundingClientRect().top + window.scrollY - topbarHeight());
  var boxTarget = Math.max(0, todayEl.offsetTop - (nav ? nav.offsetHeight : 0));
  try {
    window.scrollTo({ top: pageTarget, behavior: behavior });
    box.scrollTo({ top: boxTarget, behavior: behavior });
  } catch (e) {
    window.scrollTo(0, pageTarget);
    box.scrollTop = boxTarget;
  }
});
