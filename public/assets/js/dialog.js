// Dialoge als Überlagerung (ADR-UX-006): öffnet <dialog class="overlay-dialog"> modal. Ohne JavaScript greift :target bzw. das Attribut open (CSS).
// Schließen per Escape (nativ), Schließen-Schaltfläche (data-dialog-close) und Klick auf den Hintergrund. Fokus kehrt zum Auslöser zurück.
(() => {
  const open = (d, opener) => {
    d._opener = opener;
    if (d.open) d.close();
    d.showModal();
    (d.querySelector('[autofocus]') || d.querySelector('input:not([type=hidden]):not([readonly]), select, textarea') || d.querySelector('button'))?.focus();
  };
  document.addEventListener('click', (e) => {
    const o = e.target.closest('[data-dialog-open]');
    if (o) { const d = document.getElementById(o.dataset.dialogOpen); if (d?.showModal) { e.preventDefault(); open(d, o); } return; }
    const c = e.target.closest('[data-dialog-close]');
    if (c) { e.preventDefault(); c.closest('dialog')?.close(); return; }
    if (e.target instanceof HTMLDialogElement && e.target.classList.contains('overlay-dialog')) e.target.close(); // Klick auf den Hintergrund
  });
  document.querySelectorAll('dialog.overlay-dialog').forEach((d) => {
    d.addEventListener('close', () => { d._opener?.focus(); if (location.hash === '#' + d.id) history.replaceState(null, '', location.pathname + location.search); });
    if ((d.hasAttribute('open') || location.hash === '#' + d.id) && d.showModal) { d.removeAttribute('open'); open(d, null); }
  });
})();
