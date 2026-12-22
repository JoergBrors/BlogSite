// Artikel-Ansicht als Overlay (ADR-UX-008): lädt den Text als Fragment und zeigt ihn in einem <dialog>. Ohne JS bleibt der Link eine normale Seite.
(function () {
  'use strict';
  var dlg = null;
  function build() {
    dlg = document.createElement('dialog');
    dlg.className = 'ov-dialog';
    dlg.setAttribute('aria-label', 'Artikelansicht');
    dlg.innerHTML = '<div class="ov-bar"><strong class="ov-title"></strong><button type="button" class="btn ov-close">Schließen</button></div><div class="ov-body reader"></div>';
    document.body.appendChild(dlg);
    dlg.querySelector('.ov-close').addEventListener('click', function () { dlg.close(); });
    dlg.addEventListener('click', function (e) { if (e.target === dlg) { dlg.close(); } });
  }
  document.addEventListener('click', function (e) {
    var a = e.target.closest ? e.target.closest('a[data-overlay]') : null;
    if (!a || e.ctrlKey || e.metaKey || e.shiftKey || typeof HTMLDialogElement === 'undefined') { return; }
    e.preventDefault();
    if (!dlg) { build(); }
    dlg.querySelector('.ov-title').textContent = a.getAttribute('data-title') || 'Artikel';
    var body = dlg.querySelector('.ov-body');
    body.textContent = 'Lädt …';
    dlg.showModal();
    fetch(a.getAttribute('href') + '?teil=1', { credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) { throw new Error(r.status); }
      return r.text();
    }).then(function (html) { body.innerHTML = html; }).catch(function () { body.textContent = 'Der Text konnte nicht geladen werden.'; });
  });
})();
