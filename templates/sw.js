/* BlogSite Service Worker (ADR-016, SEC-06).
   Explizite Allowlist ausschließlich öffentlicher Ressourcen; alles andere geht ungecacht ans Netz. */
const VERSION = '__VERSION__';
const PREFIX = 'blogsite:';
const SHELL_CACHE = PREFIX + 'shell:' + VERSION;
const PAGES_CACHE = PREFIX + 'pages';
const PRECACHE = __PRECACHE__;

// Öffentliche Seiten: Startseite, Bereiche, Artikel. Nie: /suche, /api, /setup, /auth, /workspace, /admin, /audit.
const PUBLIC_PAGE = /^\/(?:|favoriten|blog|recherche|outside|impressum|datenschutz|disclaimer|support|support\/[a-z0-9][a-z0-9-]*|blog\/[a-z0-9][a-z0-9-]*|recherche\/[a-z0-9][a-z0-9-]*|outside\/[a-z0-9][a-z0-9-]*)$/;
const NEVER = /^\/(?:setup|auth|workspace|admin|audit|api|suche)(?:\/|$)/;

self.addEventListener('install', (event) => {
  self.skipWaiting(); // neue Oberfläche sofort aktiv (sonst liefert der alte Worker veraltete CSS/JS, bis alle Tabs geschlossen sind)
  event.waitUntil(caches.open(SHELL_CACHE).then((c) => c.addAll(PRECACHE.map((u) => new Request(u, { cache: 'reload' })))));
});

self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    for (const key of await caches.keys()) {
      if (key.startsWith(PREFIX) && key !== SHELL_CACHE && key !== PAGES_CACHE) await caches.delete(key);
    }
    await self.clients.claim();
  })());
});

const cacheable = (res) => res.ok && res.type === 'basic' && !/no-store|private/i.test(res.headers.get('Cache-Control') || '');

self.addEventListener('fetch', (event) => {
  const req = event.request;
  const url = new URL(req.url);
  if (req.method !== 'GET' || url.origin !== self.location.origin) return;
  const path = url.pathname.replace(/(.)\/$/, '$1');
  if (path === '/api/public/index.json') { // kleine öffentliche Titelliste für die Offline-Anzeige
    event.respondWith((async () => {
      try {
        const res = await fetch(req);
        if (cacheable(res)) (await caches.open(PAGES_CACHE)).put(url.origin + path, res.clone());
        return res;
      } catch {
        return (await (await caches.open(PAGES_CACHE)).match(url.origin + path)) || Response.error();
      }
    })());
    return;
  }
  if (/^\/media\/[0-9a-f]{64}\.(jpg|png|webp)$/.test(path)) { // öffentliche, hashbenannte Bilder: Cache höchstens einen Tag
    event.respondWith((async () => {
      const cache = await caches.open(PAGES_CACHE);
      const hit = await cache.match(req);
      const at = hit ? Date.parse(hit.headers.get('date') || '') : 0;
      if (hit && at && Date.now() - at < 86400000) return hit; // höchstens ein Tag alt; danach prüft das Netz, ob das Bild noch veröffentlicht ist
      try {
        const res = await fetch(req);
        if (res.status === 404 || res.status === 410) await cache.delete(req); // zurückgenommen: aus dem Cache entfernen
        else if (cacheable(res)) cache.put(req, res.clone());
        return res;
      } catch { return hit || Response.error(); }
    })());
    return;
  }
  if (NEVER.test(path)) return; // nie anfassen

  if (PRECACHE.includes(path) && !req.headers.has('range')) {
    event.respondWith(caches.open(SHELL_CACHE).then(async (c) => { // Netz zuerst (neue Skripte/Styles wirken sofort), Cache nur offline
      try {
        const res = await fetch(req);
        if (res.ok && res.type === 'basic') await c.put(path, res.clone());
        return res;
      } catch {
        return (await c.match(path)) || Response.error();
      }
    }));
    return;
  }

  if (PUBLIC_PAGE.test(path)) {
    event.respondWith((async () => {
      // Kontextabhängige Varianten (?q=, ?thema=) werden nicht gespeichert; es zählt der kanonische Pfad.
      const key = new Request(url.origin + path);
      const store = !url.search;
      try {
        const res = await fetch(req);
        if (store && cacheable(res)) (await caches.open(PAGES_CACHE)).put(key, res.clone());
        return res;
      } catch {
        const hit = (await (await caches.open(PAGES_CACHE)).match(key)) || (await caches.open(SHELL_CACHE).then((c) => c.match('/offline')));
        return hit || Response.error();
      }
    })());
  }
});
