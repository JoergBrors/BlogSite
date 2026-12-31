// Administration: Sidebar einklappen, mobiles Menü, Erscheinungsbild (Hell/Dunkel/System). Speichert nur Auswahlwerte, keine Daten.
// Automatisches Neuladen, solange ein Abruf wartet oder läuft (Marker data-autoreload="Sekunden"); nicht beim Tippen und nicht im Hintergrund-Tab.
(() => {
  const m = document.querySelector('[data-autoreload]');
  if (!m) return;
  const sec = Math.min(60, Math.max(5, Number(m.dataset.autoreload) || 10));
  let typed = false;
  document.addEventListener('input', () => { typed = true; });
  setTimeout(function tick() {
    if (!typed && !document.hidden && !document.querySelector('dialog[open]') && !/^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement?.tagName ?? '')) location.reload();
    else setTimeout(tick, sec * 1000);
  }, sec * 1000);
})();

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

// Scrollposition bleibt nach einer Aktion erhalten: vor dem Absenden eines POST-Formulars merken, nach der Weiterleitung auf dieselbe Seite wiederherstellen (ein Mal, nur gleicher Pfad, nicht bei Ankern).
(() => {
  const key = 'bs-admin-scroll';
  try {
    const raw = sessionStorage.getItem(key);
    sessionStorage.removeItem(key);
    const s = raw ? JSON.parse(raw) : null;
    if (s && s.path === location.pathname && !location.hash && Date.now() - s.t < 15000) {
      const go = () => scrollTo(0, s.y);
      go();
      addEventListener('load', go, { once: true });
    }
  } catch (e) { /* ohne Speicher: Standardverhalten */ }
  document.addEventListener('submit', (ev) => {
    const f = ev.target;
    if (!(f instanceof HTMLFormElement) || (f.method || '').toLowerCase() !== 'post' || ev.defaultPrevented) return;
    try { sessionStorage.setItem(key, JSON.stringify({ path: location.pathname, y: scrollY, t: Date.now() })); } catch (e) { /* ignorieren */ }
  });
})();
