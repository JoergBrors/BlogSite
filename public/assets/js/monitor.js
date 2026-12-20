(function () {
  'use strict';
  // Monitormodus: nur lesend; Aktualisierung per authentifiziertem Abruf derselben Seite (kein WebSocket, kein Cache).
  var sel = document.getElementById('mon-refresh');
  var timer = null;
  function theme(t) { try { localStorage.setItem('bds-theme', t); } catch (e) {} document.documentElement.setAttribute('data-theme', t === 'system' ? '' : t); if (t === 'system') document.documentElement.removeAttribute('data-theme'); }
  var tb = document.getElementById('mon-theme');
  if (tb) tb.addEventListener('click', function () {
    var cur = document.documentElement.getAttribute('data-theme');
    theme(cur === 'dark' ? 'light' : 'dark');
  });
  function stale() {
    var f = document.getElementById('mon-fresh');
    if (f) f.classList.toggle('stale', f.dataset.failed === '1');
  }
  function load() {
    var url = new URL(location.href);
    url.searchParams.set('refresh', sel ? sel.value : '30');
    fetch(url.toString(), { credentials: 'same-origin', cache: 'no-store', headers: { 'X-Requested-With': 'monitor' } })
      .then(function (r) { if (r.status === 401 || r.status === 403 || r.redirected) { location.reload(); throw new Error('auth'); } return r.text(); })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var nb = doc.getElementById('mon-body'), nf = doc.getElementById('mon-fresh');
        if (nb) document.getElementById('mon-body').innerHTML = nb.innerHTML;
        var f = document.getElementById('mon-fresh');
        if (nf && f) { f.textContent = nf.textContent; f.dataset.failed = '0'; }
        stale();
      })
      .catch(function () { var f = document.getElementById('mon-fresh'); if (f) { f.dataset.failed = '1'; f.textContent = 'Aktualisierung fehlgeschlagen – Daten sind nicht aktuell'; } stale(); });
  }
  function schedule() {
    if (timer) clearInterval(timer);
    timer = setInterval(function () { if (!document.hidden) load(); }, (sel ? Number(sel.value) : 30) * 1000);
  }
  if (sel) { sel.addEventListener('change', schedule); schedule(); }
})();
