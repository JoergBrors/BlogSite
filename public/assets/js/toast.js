// Zentrale Statusmeldungen (Toast-Overlay): hebt serverseitig gerenderte Meldungen [data-toast] in einen fixierten Bereich und bietet BlogSiteToast.show().
// Progressive Enhancement: ohne JavaScript bleibt die Meldung im Seitenfluss. Erfolg/Info blenden sich aus; Fehler und Warnungen bleiben bis zur Bestätigung.
(() => {
  const AUTO = { ok: 6000, info: 6000 };
  const MAX = 4;
  let region = null;
  const ensure = () => {
    if (region) return region;
    region = document.createElement('div');
    region.className = 'toast-region';
    region.setAttribute('role', 'region');
    region.setAttribute('aria-label', 'Meldungen');
    document.body.appendChild(region);
    return region;
  };
  const dismiss = (el) => {
    if (!el.isConnected) return;
    el.classList.add('is-leaving');
    const done = () => { el.remove(); };
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) done(); else setTimeout(done, 180);
  };
  const show = (message, opts = {}) => {
    const type = ['ok', 'info', 'warn', 'error'].includes(opts.type) ? opts.type : 'info';
    const text = String(message || '').trim();
    if (!text) return null;
    const box = ensure();
    const key = type + '|' + text;
    for (const t of box.children) if (t.dataset.key === key) return t; // keine Doppelmeldung
    while (box.children.length >= MAX) box.firstElementChild.remove();
    const el = document.createElement('div');
    el.className = 'toast toast-' + type;
    el.dataset.key = key;
    el.tabIndex = -1; // per Tastatur erreichbar (Escape schließt)
    el.setAttribute('role', type === 'error' || type === 'warn' ? 'alert' : 'status');
    const p = document.createElement('p');
    p.className = 'toast-text';
    p.textContent = text; // nie HTML
    el.appendChild(p);
    if (opts.href && opts.label && opts.href.startsWith('/') && !opts.href.startsWith('//')) {
      const a = document.createElement('a');
      a.className = 'toast-action';
      a.href = opts.href;
      a.textContent = opts.label;
      el.appendChild(a);
    }
    const x = document.createElement('button');
    x.type = 'button';
    x.className = 'toast-close';
    x.setAttribute('aria-label', 'Meldung schließen');
    x.textContent = '×';
    x.addEventListener('click', () => dismiss(el));
    el.appendChild(x);
    el.addEventListener('keydown', (e) => { if (e.key === 'Escape') { dismiss(el); } });
    const ms = AUTO[type];
    if (ms) {
      let timer = setTimeout(() => dismiss(el), ms);
      const hold = () => { clearTimeout(timer); };
      const resume = () => { clearTimeout(timer); timer = setTimeout(() => dismiss(el), ms); };
      el.addEventListener('mouseenter', hold);
      el.addEventListener('mouseleave', resume);
      el.addEventListener('focusin', hold);
      el.addEventListener('focusout', resume);
    }
    box.appendChild(el);
    return el;
  };
  window.BlogSiteToast = { show };
  const lift = () => {
    document.querySelectorAll('[data-toast]').forEach((n) => {
      const t = show(n.textContent, { type: n.dataset.toast, href: n.dataset.toastHref, label: n.dataset.toastLabel });
      if (t) { n.hidden = true; } // Overlay hat die Meldung übernommen
    });
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', lift); else lift();
})();
