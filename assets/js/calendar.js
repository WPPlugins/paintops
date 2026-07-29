document.addEventListener('DOMContentLoaded', function () {
  if (window.innerWidth <= 768) {
    const todayEl = document.getElementById('scrollToToday');
    if (todayEl) {
      todayEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }
});
