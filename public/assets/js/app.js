// BlogSite – progressive Erweiterung der serverseitig gerenderten Seiten.
// Seitenwechsel-Überblendung nur, wo sie getestet ist: Playwright-WebKit 27.2 stürzt bei Mobilbreite (390 px) in startViewTransition ab; bis zur Prüfung in echtem Safari bleibt sie dort aus (reine Zusatzanimation, ADR-015).
const VIEW_TRANSITIONS = !/^((?!chrome|android|crios|fxios|edg).)*safari/i.test(navigator.userAgent);
// Ohne JavaScript bleiben alle Seiten, Links und Formulare (GET) funktionsfähig.
// Verantwortlich für: Navigation ohne Neuladen (ADR-010), Suchfenster (ADR-009), Sheet (ADR-007),
// Tastatur (ADR-005), Theme (ADR-013), Offline-Hinweis (ADR-016).

const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => [...r.querySelectorAll(s)];
const wide = matchMedia('(min-width: 768px)');
const desktop3 = matchMedia('(min-width: 1280px)');
const desktop2 = matchMedia('(min-width: 1024px)');
const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');

const searchDlg = $('#search');
const sheetDlg = $('#sheet');
let lastFocus = null;
let renderedUrl = location.pathname + location.search;
let navToken = 0;

history.scrollRestoration = 'manual';

/* ---------- Theme (System → Hell → Dunkel) ---------- */
const THEMES = ['system', 'light', 'dark'];
const L = (() => { try { return JSON.parse(document.documentElement.dataset.i18n || '{}'); } catch { return {}; } })();
const tr = (k, fb) => L[k] || fb;
const THEME_LABEL = { system: tr('theme.system', 'System'), light: tr('theme.light', 'Hell'), dark: tr('theme.dark', 'Dunkel') };
const readTheme = () => { try { return localStorage.getItem('bds-theme') || 'system'; } catch { return 'system'; } };
function applyTheme(mode) {
  if (mode === 'system') delete document.documentElement.dataset.theme;
  else document.documentElement.dataset.theme = mode;
  try { mode === 'system' ? localStorage.removeItem('bds-theme') : localStorage.setItem('bds-theme', mode); } catch { /* ignorieren */ }
  const next = THEMES[(THEMES.indexOf(mode) + 1) % THEMES.length];
  $$('[data-theme-toggle]').forEach((b) => {
    b.setAttribute('aria-label', `${tr("theme.prefix", "Darstellung")}: ${THEME_LABEL[mode]}. ${tr("theme.switch_to", "Wechseln zu")} ${THEME_LABEL[next]}`);
    const l = $('[data-theme-label]', b);
    if (l) l.textContent = `${tr("theme.prefix", "Darstellung")}: ${THEME_LABEL[mode]}`;
  });
}

/* ---------- Layout-Zustand (Spalten einklappen) ---------- */
const readLayout = () => { try { return JSON.parse(localStorage.getItem('bds-layout') || '{}'); } catch { return {}; } };
const writeLayout = (l) => { try { localStorage.setItem('bds-layout', JSON.stringify(l)); } catch { /* ignorieren */ } };
function syncToggles() {
  const shell = $('#shell');
  if (!shell) return;
  const navOpen = desktop3.matches ? shell.dataset.nav !== 'collapsed' : shell.dataset.pop === 'open';
  $$('[data-nav-toggle]').forEach((b) => b.setAttribute('aria-expanded', String(navOpen)));
  $$('[data-list-toggle]').forEach((b) => b.setAttribute('aria-expanded', String(shell.dataset.list !== 'collapsed')));
}
function applyLayout() {
  const shell = $('#shell');
  if (!shell) return;
  const l = readLayout();
  shell.dataset.nav = l.nav === 'collapsed' ? 'collapsed' : 'open';
  shell.dataset.list = l.list === 'collapsed' ? 'collapsed' : 'open';
  delete shell.dataset.pop;
  syncToggles();
}
function toggleNav() {
  const shell = $('#shell');
  if (!shell) return;
  if (desktop3.matches) {
    const collapsed = shell.dataset.nav !== 'collapsed';
    shell.dataset.nav = collapsed ? 'collapsed' : 'open';
    writeLayout({ ...readLayout(), nav: shell.dataset.nav });
  } else if (desktop2.matches) {
    if (shell.dataset.pop === 'open') delete shell.dataset.pop; else shell.dataset.pop = 'open';
  }
  syncToggles();
  (shell.dataset.pop === 'open' || shell.dataset.nav === 'open' ? $('#nav a') : $('.nav-show:not([hidden])', shell))?.focus({ preventScroll: true });
}
function toggleList() {
  const shell = $('#shell');
  if (!shell) return;
  const collapsed = shell.dataset.list !== 'collapsed';
  shell.dataset.list = collapsed ? 'collapsed' : 'open';
  writeLayout({ ...readLayout(), list: shell.dataset.list });
  syncToggles();
  (collapsed ? ($('.switch-btn', shell) || $('[data-list-toggle]', shell)) : $('#list-q'))?.focus({ preventScroll: true });
}

/* ---------- Navigation ohne Neuladen ---------- */
const scroller = () => (wide.matches ? $('.reader') : null);
function saveScroll() {
  const r = scroller();
  history.replaceState({ ...(history.state || {}), nav: true, sy: r ? r.scrollTop : scrollY, ly: $('.list')?.scrollTop || 0 }, '');
}
function restoreScroll(s) {
  const r = scroller();
  if (r) r.scrollTop = s?.sy || 0; else scrollTo(0, s?.sy || 0);
  const l = $('.list');
  if (l && wide.matches) l.scrollTop = s?.ly || 0;
}
function markTabs(area) {
  $$('.tabbar a').forEach((a) => {
    const key = { '/': 'home', '/suche': 'suche', '/blog': 'blog', '/recherche': 'recherche', '/outside': 'outside' }[new URL(a.href).pathname];
    if (key === area) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
  });
}
function closeOverlays() {
  if (searchDlg.open) searchDlg.close();
  if (sheetDlg.open) sheetDlg.close();
}
function swapView(next) {
  const cur = $('#view');
  const sameList = cur.dataset.listKey && cur.dataset.listKey === next.dataset.listKey && $('#shell') && $('#shell', next);
  if (sameList) {
    // Liste und ihre Scrollposition bleiben stehen; nur Treffer-Markierung und Reader wechseln (ADR-003).
    const shell = $('#shell');
    shell.classList.toggle('has-article', $('#shell', next).classList.contains('has-article'));
    $('#list-hits').replaceChildren(...$('#list-hits', next).childNodes);
    $('#reader').replaceWith($('#reader', next));
  } else {
    cur.replaceWith(next);
    applyLayout();
  }
  const view = $('#view');
  view.dataset.title = next.dataset.title;
  view.dataset.listKey = next.dataset.listKey;
  view.dataset.area = next.dataset.area;
  document.body.dataset.area = next.dataset.area;
  document.title = next.dataset.title;
  markTabs(next.dataset.area);
  applyTheme(readTheme());
  syncToggles();
  syncFavs();
}
// Kurzlebiger Speicher für vorab geladene öffentliche Seiten (nur Arbeitsspeicher, nie persistent).
const prefetched = new Map();
const PUBLIC_PATH = /^\/(blog|recherche|outside)(\/|$)|^\/suche$|^\/favoriten$|^\/$/;
function fetchPage(url, fresh = false) {
  return fetch(url, { headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin', ...(fresh ? { cache: 'reload' } : {}) }).then(async (res) => {
    if (res.status >= 500) throw new Error('server');
    const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
    if (!$('#view', doc)) throw new Error('shape');
    return doc;
  });
}
function prefetch(a) {
  if (!a || a.origin !== location.origin || !PUBLIC_PATH.test(a.pathname) || a.target || a.hasAttribute('download')) return;
  const key = a.pathname + a.search;
  if (key === renderedUrl || prefetched.has(key)) return;
  const entry = { at: Date.now(), p: fetchPage(key) };
  entry.p.catch(() => prefetched.delete(key));
  prefetched.set(key, entry);
  if (prefetched.size > 12) prefetched.delete(prefetched.keys().next().value);
}
['pointerover', 'focusin', 'touchstart'].forEach((t) => document.addEventListener(t, (e) => prefetch(e.target.closest?.('a')), { passive: true }));
async function navigate(url, { push = true, replace = false, restore = null, fresh = false } = {}) {
  const token = ++navToken;
  closeOverlays();
  if (push || replace) saveScroll();
  if (restore === 'keep') restore = history.state; // Aktualisieren: Scrollposition behalten
  let doc;
  const view0 = $('#view');
  view0?.setAttribute('aria-busy', 'true'); // sofortige Rückmeldung (gedimmter Reader)
  try {
    const u0 = new URL(url, location.href);
    const hit = fresh ? null : prefetched.get(u0.pathname + u0.search);
    prefetched.delete(u0.pathname + u0.search);
    doc = await (hit && Date.now() - hit.at < 30000 ? hit.p : fetchPage(url, fresh));
  } catch {
    view0?.removeAttribute('aria-busy');
    location.href = url; // Servicearbeiter liefert gespeicherte Seite oder /offline
    return;
  }
  if (token !== navToken) return;
  const sameListArticle = $('#shell.has-article') && $('#shell.has-article', doc) && $('#view').dataset.listKey === $('#view', doc).dataset.listKey;
  const apply = () => { swapView($('#view', doc)); $('#view')?.removeAttribute('aria-busy'); };
  if (VIEW_TRANSITIONS && document.startViewTransition && !matchMedia('(prefers-reduced-motion: reduce)').matches) await document.startViewTransition(apply).updateCallbackDone;
  else apply();
  const u = new URL(url, location.href);
  if (replace || (push && sameListArticle)) history.replaceState({ nav: true }, '', u.pathname + u.search);
  else if (push) history.pushState({ nav: true }, '', u.pathname + u.search);
  renderedUrl = u.pathname + u.search;
  if (restore) restoreScroll(restore);
  else { restoreScroll(null); }
  if (!restore) ($('[data-focus]') || $('#reader'))?.focus({ preventScroll: true });
}

document.addEventListener('click', (e) => {
  const a = e.target.closest('a');
  if (!a) return;
  if (a.matches('[data-search-open]') && !(e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) && e.button === 0) {
    e.preventDefault();
    openSearch();
    return;
  }
  if (a.matches('[data-search-close]')) { e.preventDefault(); closeSearch(); return; }
  if (a.matches('[data-back]') && history.state?.nav && !(e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) && e.button === 0) {
    e.preventDefault();
    history.back();
    return;
  }
  if (!a.matches('[data-nav], [data-back]')) return;
  if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || a.target || a.origin !== location.origin) return;
  e.preventDefault();
  navigate(a.pathname + a.search);
});

addEventListener('popstate', () => {
  const s = history.state;
  const url = location.pathname + location.search;
  if (location.pathname === '/suche' && s?.search) {
    const behind = s.behind || '/';
    const open = () => openSearch({ push: false, q: new URLSearchParams(location.search).get('q') ?? '' });
    if (renderedUrl !== behind) navigate(behind, { push: false }).then(open); else open();
    return;
  }
  closeOverlays();
  if (url !== renderedUrl) navigate(url, { push: false, restore: s });
  else restoreScroll(s);
});

/* ---------- Suchfenster ---------- */
let searchTimer = 0;
const hitsOf = (root) => $$('a.hit', root);
async function runSearch(box, { q, bereich = '', thema = '', inSearch = false }) {
  const params = new URLSearchParams({ q });
  if (bereich) params.set('bereich', bereich);
  if (thema) params.set('thema', thema);
  if (inSearch) params.set('in', 'suche');
  try {
    const res = await fetch('/api/public/search?' + params, { credentials: 'same-origin' });
    if (!res.ok) throw new Error('api');
    return await res.json();
  } catch {
    return offlineSearch(q, box);
  }
}
async function offlineSearch(q, box) {
  try {
    const res = await fetch('/api/public/index.json');
    const { items } = await res.json();
    const t = q.toLowerCase();
    const hits = items.filter((i) => i.title.toLowerCase().includes(t));
    const li = hits.map((i) => `<li><a class="hit" href="${encodeURI(i.path)}" data-nav data-hit><span class="hit-text"><strong></strong></span></a></li>`);
    const frag = document.createElement('ul');
    frag.innerHTML = li.join('');
    $$('strong', frag).forEach((s, i) => { s.textContent = hits[i].title; });
    return { count: hits.length, html: frag.innerHTML, offline: true };
  } catch {
    return { count: 0, html: '<li class="empty">' + tr('js.search_offline', 'Offline: Die Suche ist nur online verfügbar.') + '</li>', offline: true };
  }
}
function paint(hitsEl, countEl, data) {
  hitsEl.innerHTML = data.html;
  countEl.textContent = (data.offline ? tr('js.offline_saved', 'Offline, nur gespeicherte Artikel: ') : '') + (data.count === 1 ? tr('count.one', '1 Artikel') : tr('count.n', '{n} Artikel').replace('{n}', data.count));
  markCurrent(hitsEl);
}
function markCurrent(root) {
  $$('a.hit', root).forEach((a) => { if (a.pathname === location.pathname) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current'); });
}
function searchParams() {
  const f = $('.search-form', searchDlg);
  return { q: $('#q').value.trim(), bereich: $('input[name=bereich]:checked', f)?.value || '', thema: $('input[name=thema]', f)?.value || '', inSearch: true };
}
function updateSearchUrl() {
  const p = searchParams();
  const qs = new URLSearchParams({ in: 'suche' });
  if (p.q) qs.set('q', p.q);
  if (p.bereich) qs.set('bereich', p.bereich);
  if (p.thema) qs.set('thema', p.thema);
  history.replaceState({ ...(history.state || {}), search: true }, '', '/suche?' + qs);
}
async function refreshSearch() {
  const p = searchParams();
  const data = await runSearch(searchDlg, p);
  paint($('#search-hits'), $('#search-count'), data);
  updateSearchUrl();
}
function openSearch({ push = true, q = null } = {}) {
  if (sheetDlg.open) sheetDlg.close();
  lastFocus = document.activeElement;
  if (q !== null) $('#q').value = q;
  if (searchDlg.open) searchDlg.close(); // SSR-Zustand (ohne JS "open") in modalen Dialog überführen
  searchDlg.showModal();
  if (push) {
    saveScroll();
    history.pushState({ nav: true, search: true, pushed: true, behind: renderedUrl }, '', '/suche');
    if (!$('#search-hits').children.length) refreshSearch();
  }
  $('#q').focus({ preventScroll: true });
  $('#q').select();
}
function closeSearch() {
  if (history.state?.search && history.state.pushed) { history.back(); return; }
  // Direkt geladene /suche-Seite: zurück zur Startseite, ohne neuen Verlaufseintrag
  searchDlg.close();
  if (location.pathname === '/suche') history.replaceState({ nav: true }, '', '/');
  renderedUrl = '/';
  (lastFocus?.isConnected ? lastFocus : $('#reader'))?.focus({ preventScroll: true });
}
searchDlg.addEventListener('cancel', (e) => { e.preventDefault(); closeSearch(); });
searchDlg.addEventListener('close', () => { if (lastFocus?.isConnected) lastFocus.focus({ preventScroll: true }); });
searchDlg.addEventListener('click', (e) => { if (e.target === searchDlg && !e.target.closest('.overlay-head, form, ul')) { const r = searchDlg.getBoundingClientRect(); if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) closeSearch(); } });
$('#q').addEventListener('input', () => { clearTimeout(searchTimer); searchTimer = setTimeout(refreshSearch, 150); });
$$('.search-form input[name=bereich]', searchDlg).forEach((r) => r.addEventListener('change', refreshSearch));
$('.search-form', searchDlg).addEventListener('submit', (e) => { e.preventDefault(); clearTimeout(searchTimer); refreshSearch().then(() => hitsOf(searchDlg)[0]?.focus()); });

/* ---------- Liste: Live-Filter ---------- */
document.addEventListener('input', (e) => {
  const input = e.target.closest('#list-q');
  if (!input) return;
  clearTimeout(searchTimer);
  searchTimer = setTimeout(async () => {
    const form = input.form;
    const section = ['blog', 'recherche', 'outside'].includes(form.dataset.area) ? form.dataset.area : '';
    const data = await runSearch(form, { q: input.value.trim(), bereich: section || $('input[name=bereich]', form)?.value || '', thema: $('input[name=thema]', form)?.value || '', inSearch: !!$('input[name=in]', form) });
    paint($('#list-hits'), $('#list-count'), data);
    const u = new URL(location.href);
    if (input.value.trim()) u.searchParams.set('q', input.value.trim()); else u.searchParams.delete('q');
    history.replaceState(history.state, '', u.pathname + u.search);
    renderedUrl = u.pathname + u.search;
    const view = $('#view');
    const parts = (view.dataset.listKey || '').split('|');
    if (parts.length === 4) { parts[2] = input.value.trim(); view.dataset.listKey = parts.join('|'); }
  }, 150);
});
document.addEventListener('submit', (e) => { if (e.target.matches('[data-list-search]')) { e.preventDefault(); hitsOf($('#list'))[0]?.focus(); } });

/* ---------- Sheet "Artikel wechseln" (ADR-007) ---------- */
function openSheet(trigger) {
  const hits = $('#list-hits');
  if (!hits) return;
  lastFocus = trigger;
  const q = $('#list-q')?.value.trim();
  const thema = $('.active-filter strong')?.textContent;
  $('#sheet-title').textContent = q || $('#shell')?.dataset.area === 'suche' || $('#list-title')?.textContent === tr('search.hits', 'Suchtreffer') ? tr('sheet.others', 'Andere Treffer') : tr('sheet.title', 'Artikel wechseln');
  $('#sheet-context').textContent = [q && `Suche: „${q}“`, thema && `Thema: ${thema}`, $('#list-count')?.textContent].filter(Boolean).join(' · ');
  $('#sheet-hits').replaceChildren(...hits.cloneNode(true).childNodes);
  $('#sheet-filter').value = '';
  markCurrent($('#sheet-hits'));
  sheetDlg.showModal();
}
function closeSheet() { sheetDlg.close(); }
sheetDlg.addEventListener('close', () => { if (lastFocus?.isConnected) lastFocus.focus({ preventScroll: true }); });
sheetDlg.addEventListener('click', (e) => { if (e.target === sheetDlg) { const r = sheetDlg.getBoundingClientRect(); if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) closeSheet(); } });
$('#sheet-filter').addEventListener('input', (e) => {
  const t = e.target.value.trim().toLowerCase();
  $$('#sheet-hits li').forEach((li) => { li.hidden = !!t && !li.textContent.toLowerCase().includes(t); });
});

/* ---------- Tastatur (ADR-005) ---------- */
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && (searchDlg.open || sheetDlg.open)) {
    // Escape schließt die oberste Überlagerung, auch wenn das Suchfeld sonst zuerst seinen Text leeren würde (ADR-005)
    e.preventDefault();
    if (sheetDlg.open) closeSheet(); else closeSearch();
    return;
  }
  if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && e.key.toLowerCase() === 'k') {
    e.preventDefault();
    if (!searchDlg.open) openSearch(); else $('#q').focus();
    return;
  }
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    const root = e.target.closest('#search, #sheet, #list');
    if (!root) return;
    const hits = hitsOf(root).filter((a) => !a.closest('li')?.hidden);
    if (!hits.length) return;
    const i = hits.indexOf(document.activeElement);
    const input = $('input[type=search]', root);
    if (e.key === 'ArrowDown') { e.preventDefault(); hits[Math.min(i + 1, hits.length - 1)].focus(); }
    else if (i <= 0 && input) { e.preventDefault(); input.focus(); }
    else if (i > 0) { e.preventDefault(); hits[i - 1].focus(); }
    return;
  }
  if (e.key === 'Escape' && !searchDlg.open && !sheetDlg.open && !e.target.closest('input, textarea')) {
    const back = $('#shell.has-article [data-back]');
    if (back) { e.preventDefault(); back.click(); }
  }
});

/* ---------- Startseite: Menü eingeklappt, auf Wunsch ausklappbar ---------- */
function toggleHomeMenu(btn, force) {
  const nav = $('#home-nav');
  if (!nav) return;
  const open = force ?? nav.hidden;
  nav.hidden = !open;
  (btn || $('[data-home-menu]'))?.setAttribute('aria-expanded', String(open));
  if (open) $('a', nav)?.focus({ preventScroll: true });
}
document.addEventListener('click', (e) => {
  const nav = $('#home-nav');
  if (nav && !nav.hidden && (!e.target.closest('#home-nav, [data-home-menu]') || e.target.closest('#home-nav a'))) toggleHomeMenu(null, false);
});
document.addEventListener('keydown', (e) => {
  const nav = $('#home-nav');
  if (e.key === 'Escape' && nav && !nav.hidden) { toggleHomeMenu(null, false); $('[data-home-menu]')?.focus(); }
});

/* ---------- Sonstige Klicks ---------- */
document.addEventListener('click', (e) => {
  const t = e.target.closest('button');
  if (!t) return;
  if (t.matches('[data-theme-toggle]')) { applyTheme(THEMES[(THEMES.indexOf(readTheme()) + 1) % THEMES.length]); }
  else if (t.matches('[data-home-menu]')) toggleHomeMenu(t);
  else if (t.matches('[data-nav-toggle]')) toggleNav();
  else if (t.matches('[data-list-toggle]')) toggleList();
  else if (t.matches('[data-sheet-open]')) openSheet(t);
  else if (t.matches('[data-sheet-close]')) closeSheet();
});
desktop3.addEventListener('change', () => { const s = $('#shell'); if (s) { delete s.dataset.pop; syncToggles(); } });
desktop2.addEventListener('change', () => { const s = $('#shell'); if (s) { delete s.dataset.pop; syncToggles(); } });
document.addEventListener('click', (e) => {
  const shell = $('#shell');
  if (shell?.dataset.pop === 'open' && !e.target.closest('#nav, [data-nav-toggle]')) { delete shell.dataset.pop; syncToggles(); }
});

/* ---------- Offline-Hinweis und Service Worker ---------- */
const offlineNote = $('#offline');
// navigator.onLine erkennt nur fehlende Netzverbindung, nicht einen nicht erreichbaren Server (z. B. Firefox, Captive Portal):
// zusätzlich prüft eine kleine, nie gecachte Anfrage, ob der Server antwortet.
let reachable = true;
const connection = () => { offlineNote.hidden = navigator.onLine && reachable; };
const probe = async () => {
  try { reachable = (await fetch('/api/public/ping', { cache: 'no-store', credentials: 'omit' })).status === 204; } catch { reachable = false; }
  connection();
};
addEventListener('online', () => { connection(); probe(); });
addEventListener('offline', connection);
document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') probe(); });
addEventListener('load', () => setTimeout(probe, 300)); // nach dem Laden, damit LCP/INP nicht berührt werden
connection();
if ('serviceWorker' in navigator && isSecureContext) {
  addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
}

/* ---------- Favoriten (nur lokal im Browser, nie zum Server) ---------- */
const FAV_KEY = 'bs-favs';
const FAV_PATH = /^\/(blog|recherche|outside)\/[a-z0-9][a-z0-9-]{0,118}$/;
const favRead = () => {
  try { const a = JSON.parse(localStorage.getItem(FAV_KEY) || '[]'); return (Array.isArray(a) ? a : []).filter((f) => f && typeof f.p === 'string' && FAV_PATH.test(f.p)).slice(0, 200); } catch { return []; }
};
const favWrite = (a) => { try { localStorage.setItem(FAV_KEY, JSON.stringify(a.slice(0, 200))); } catch { /* Speicher voll oder gesperrt */ } };
function syncFavs() {
  const have = new Set(favRead().map((f) => f.p));
  $$('[data-fav]').forEach((b) => {
    const on = have.has(b.dataset.path);
    b.setAttribute('aria-pressed', String(on));
    const l = $('.fav-label', b);
    if (l) l.textContent = on ? tr('fav.remove', 'Aus Favoriten entfernen') : tr('fav.add', 'Zu Favoriten');
  });
  const ul = $('#fav-list');
  if (!ul) return;
  const favs = favRead();
  ul.replaceChildren(...favs.map((f) => {
    const li = document.createElement('li');
    const a = document.createElement('a');
    a.href = f.p; a.setAttribute('data-nav', ''); a.textContent = String(f.t || f.p).slice(0, 200);
    const rm = document.createElement('button');
    rm.type = 'button'; rm.className = 'tool'; rm.dataset.favRemove = f.p; rm.textContent = tr('fav.remove', 'Aus Favoriten entfernen');
    li.append(a, ' ', rm);
    return li;
  }));
  const empty = $('#fav-empty');
  if (empty) empty.hidden = favs.length > 0;
}
document.addEventListener('click', (e) => {
  const b = e.target.closest?.('[data-fav], [data-fav-remove]');
  if (!b) return;
  const path = b.dataset.path || b.dataset.favRemove;
  if (!FAV_PATH.test(path || '')) return;
  const all = favRead();
  const has = all.some((f) => f.p === path);
  if (has) favWrite(all.filter((f) => f.p !== path));
  else if (b.matches('[data-fav]')) favWrite([{ p: path, t: String(b.dataset.title || '').slice(0, 200), a: Date.now() }, ...all]);
  syncFavs();
});
addEventListener('storage', (e) => { if (e.key === FAV_KEY) syncFavs(); });

/* ---------- Aktualisieren: Button und Ziehen am Seitenanfang (Touch) ---------- */
let refreshing = false;
async function refreshPage() {
  if (refreshing) return;
  refreshing = true;
  const btns = $$('[data-refresh]');
  btns.forEach((b) => b.classList.add('is-spinning'));
  try {
    try { (await navigator.serviceWorker?.getRegistration())?.update(); } catch { /* ohne Servicearbeiter */ }
    prefetched.clear();
    if (PUBLIC_PATH.test(location.pathname)) await navigate(location.pathname + location.search, { push: false, replace: true, restore: 'keep', fresh: true });
    else { location.reload(); return; }
  } finally {
    refreshing = false;
    btns.forEach((b) => b.classList.remove('is-spinning'));
  }
}
document.addEventListener('click', (e) => { if (e.target.closest?.('[data-refresh]')) refreshPage(); });
const ptr = document.createElement('div');
ptr.className = 'ptr'; ptr.setAttribute('aria-hidden', 'true');
ptr.innerHTML = '<span></span>';
document.body.append(ptr);
const PTR_AT = 80;
let ptrY0 = 0, ptrDist = 0, ptrOn = false, ptrScroller = null;
const scrollerOf = (el) => {
  for (let n = el; n && n !== document.body; n = n.parentElement) {
    if (/(auto|scroll)/.test(getComputedStyle(n).overflowY) && n.scrollHeight > n.clientHeight) return n;
  }
  return document.scrollingElement || document.documentElement;
};
const ptrReset = () => { ptrOn = false; ptrDist = 0; ptr.classList.remove('show', 'ready'); ptr.style.transform = ''; };
addEventListener('touchstart', (e) => {
  if (e.touches.length !== 1 || refreshing || e.target.closest?.('dialog[open], input, textarea, select, .video-stage, .editor, [contenteditable]')) return;
  ptrScroller = scrollerOf(e.target);
  if (ptrScroller.scrollTop > 0) return;
  ptrY0 = e.touches[0].clientY; ptrOn = true; ptrDist = 0;
}, { passive: true });
addEventListener('touchmove', (e) => {
  if (!ptrOn) return;
  ptrDist = e.touches[0].clientY - ptrY0;
  if (ptrDist <= 8 || ptrScroller.scrollTop > 0) { ptr.classList.remove('show', 'ready'); return; }
  ptr.classList.add('show');
  ptr.classList.toggle('ready', ptrDist > PTR_AT);
  ptr.style.transform = `translate(-50%, ${Math.min(ptrDist / 2.5, 56)}px)`;
  ptr.firstChild.title = ptrDist > PTR_AT ? tr('refresh.release', 'Loslassen zum Aktualisieren') : tr('refresh.pull', 'Zum Aktualisieren ziehen');
}, { passive: true });
addEventListener('touchend', () => { const go = ptrOn && ptrDist > PTR_AT; ptrReset(); if (go) refreshPage(); }, { passive: true });
addEventListener('touchcancel', ptrReset, { passive: true });

/* ---------- Start ---------- */
syncFavs();
applyTheme(readTheme());
applyLayout();
if (searchDlg.open) {
  // Direkt geladene /suche-Seite: als modales Fenster öffnen, Verlaufseintrag markieren
  history.replaceState({ nav: true, search: true, pushed: false, behind: '/' }, '', location.pathname + location.search);
  renderedUrl = '/';
  openSearch({ push: false });
} else if (history.state && (history.state.sy || history.state.ly)) {
  restoreScroll(history.state);
}

/* ---------- Videos: Zwei-Klick-Einbettung (ADR-GENERAL, ADR-016) ----------
   Bis zum Klick besteht keine Verbindung zum Anbieter. Die iframe-Adresse entsteht nur aus Anbieter und geprüfter ID. */
const VIDEO_SRC = {
  youtube: (id, start) => `https://www.youtube-nocookie.com/embed/${id}?rel=0${start ? '&start=' + start : ''}`,
  vimeo: (id) => `https://player.vimeo.com/video/${id}?dnt=1`,
};
const VIDEO_ID = { youtube: /^[A-Za-z0-9_-]{11}$/, vimeo: /^\d{6,12}$/ };
document.addEventListener('click', (e) => {
  const btn = e.target.closest?.('.video-load');
  if (!btn) return;
  const fig = btn.closest('figure.video-embed');
  const { provider, id, title } = fig?.dataset || {};
  if (!VIDEO_SRC[provider] || !VIDEO_ID[provider].test(id || '')) return;
  if (!navigator.onLine) { btn.textContent = tr('js.video_offline', 'Offline: Video nicht verfügbar'); return; }
  const frame = document.createElement('iframe');
  frame.src = VIDEO_SRC[provider](id, Math.min(86400, parseInt(fig.dataset.start, 10) || 0));
  frame.title = title || tr('js.video', 'Video');
  frame.allow = 'fullscreen; picture-in-picture';
  frame.allowFullscreen = true;
  frame.referrerPolicy = 'strict-origin-when-cross-origin';
  frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation');
  fig.querySelector('.video-stage').replaceChildren(frame);
  frame.focus();
});
