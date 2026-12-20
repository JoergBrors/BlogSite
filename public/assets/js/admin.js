// Administration: Sidebar einklappen, mobiles Menü, Erscheinungsbild (Hell/Dunkel/System). Speichert nur Auswahlwerte, keine Daten.
(() => {
  const shell = document.querySelector('.mc-shell');
  if (!shell) return;
  const get = (k) => { try { return localStorage.getItem(k); } catch { return null; } };
  const set = (k, v) => { try { v === null ? localStorage.removeItem(k) : localStorage.setItem(k, v); } catch { /* gesperrt */ } };
  if (get('mc-collapsed') === '1') shell.dataset.collapsed = 'true';
  document.querySelector('[data-mc="collapse"]')?.addEventListener('click', () => { const on = shell.dataset.collapsed !== 'true'; shell.dataset.collapsed = String(on); set('mc-collapsed', on ? '1' : '0'); });
  const menu = document.querySelector('[data-mc="menu"]');
  menu?.addEventListener('click', () => { const on = shell.dataset.open !== 'true'; shell.dataset.open = String(on); menu.setAttribute('aria-expanded', String(on)); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && shell.dataset.open === 'true') { shell.dataset.open = 'false'; menu?.setAttribute('aria-expanded', 'false'); menu?.focus(); } });
  const btn = document.querySelector('[data-mc="theme"]');
  const label = () => { const t = get('bds-theme'); if (btn) btn.querySelector('.lbl').textContent = 'Design: ' + (t === 'light' ? 'Hell' : t === 'dark' ? 'Dunkel' : 'System'); };
  btn?.addEventListener('click', () => {
    const t = get('bds-theme'); const next = t === 'light' ? 'dark' : t === 'dark' ? null : 'light';
    set('bds-theme', next); if (next) document.documentElement.dataset.theme = next; else delete document.documentElement.dataset.theme; label();
  });
  label();
})();
