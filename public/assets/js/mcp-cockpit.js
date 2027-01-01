// MCP-Cockpit: Kopieren-Schaltflächen und Werkzeugsuche (Progressive Enhancement; ohne JavaScript bleibt alles bedienbar, nur ohne diese Komfortfunktionen).
(() => {
  document.querySelectorAll('[data-copy]').forEach((b) => {
    b.hidden = false;
    b.addEventListener('click', async () => {
      try { await navigator.clipboard.writeText(b.dataset.copy || ''); window.BlogSiteToast?.show('In die Zwischenablage kopiert.', { type: 'info' }); }
      catch { window.BlogSiteToast?.show('Kopieren nicht möglich; bitte den Wert markieren und manuell kopieren.', { type: 'warn' }); }
    });
  });
  const f = document.querySelector('[data-tool-filter]');
  if (!f) return;
  const groups = [...document.querySelectorAll('[data-tool-group]')];
  f.addEventListener('input', () => {
    const q = f.value.trim().toLowerCase();
    groups.forEach((g) => {
      let hit = 0;
      g.querySelectorAll('[data-tool-row]').forEach((r) => { const m = !q || (r.dataset.search || '').includes(q); r.hidden = !m; if (m) hit++; });
      g.hidden = q !== '' && hit === 0;
      if (q !== '' && hit > 0) g.open = true;
    });
  });
})();
