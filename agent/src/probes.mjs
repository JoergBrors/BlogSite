// Gemeinsames Prüfsystem der Runtime (ADR-PLATFORM-011): reine Lese-/Prüfaufrufe ohne fachliche Änderung. Gemeldet werden nur Statuscodes
// und kurze, unkritische Angaben (nie Schlüssel, Tokens oder Inhalte). Befehl `probe` mit {type, ...}.
import { discoverFeed } from './feed-discovery.mjs';
import { runSource } from './catalog/engine.mjs';
import { enrichTest } from './catalog/enrich/lab.mjs';
import { discoverFields, previewRules, lookupTarget } from './catalog/discover.mjs';
import { HttpClient } from './gateway/mcp-client.mjs';
import { safeFetch } from './gateway/ssrf.mjs';
import { discoverOAuth } from './gateway/oauth.mjs';
import { validateSchedule, nextFire, iso } from './schedule.mjs';

export const PROBES = ['secret', 'feed', 'azure', 'mcp', 'schedule', 'catalog'];
const SECRET_REF = /^(?:[A-Z][A-Z0-9_]{2,63}|[a-z0-9][a-z0-9_-]{1,23})$/;

/** Metadaten für die Auswahl in BlogSite: nur Namen `server/werkzeug` (kompakt, passt in die Quittung), nie Beschreibungen oder Inhalte. */
export async function mcpInventory(gateway, budget = 1700) {
  const ids = [...gateway.servers.keys()].slice(0, 10); const t = []; const f = []; let used = 0;
  for (const id of ids) {
    try { await gateway.discover(id); } catch { f.push(id); continue; }
    for (const x of gateway.registry.list().filter((r) => r.server === id).slice(0, 60)) {
      const k = `${id}/${x.name}`; if (!/^[a-z0-9_-]{1,40}\/[\w.\-]{1,64}$/.test(k) || used + k.length + 4 > budget) continue; t.push(k); used += k.length + 4;
    }
  }
  return { code: ids.length ? 'ok' : 'no_servers', data: { t, f } };
}

/** MCP-Server per URL abfragen (nur initialize + tools/list, nie tools/call): Auth-Art erkennen (keine/OAuth mit Discovery/Bearer-Schlüssel) und, wenn ohne Anmeldung möglich, Werkzeuge listen. Keine Tokens, nur Kürzel. */
export async function mcpUrlProbe(name, rawUrl, o = {}) {
  let u; try { u = new URL(rawUrl); } catch { return { code: 'invalid' }; }
  if (u.protocol !== 'https:' || u.username || u.password) return { code: 'blocked' };
  const allowHosts = [u.hostname];
  const opts = { allowHosts, ...o };
  const client = new HttpClient({ url: rawUrl, ...opts });
  try {
    await client.start();
    const t = []; let cursor;
    for (let i = 0; i < 20 && t.length < 200; i++) {
      const r = await client.request('tools/list', cursor ? { cursor } : {});
      for (const x of Array.isArray(r?.tools) ? r.tools : []) { const k = `${name}/${x?.name}`; if (/^[a-z0-9_-]{1,40}\/[\w.\-]{1,64}$/.test(k) && t.length < 60) t.push(k); }
      cursor = typeof r?.nextCursor === 'string' && r.nextCursor ? r.nextCursor : undefined; if (!cursor) break;
    }
    return { code: 'ok', data: { a: 'none', t } };
  } catch (e) {
    if (e?.code !== 'auth_required') return { code: /Erlaubnisliste|gesperrt|Nur HTTPS/.test(String(e?.message)) ? 'blocked' : 'network' };
    try { // Anmeldung nötig: Discovery der OAuth-Metadaten (RFC 9728/8414)
      const pr = await safeFetch(`${u.origin}/.well-known/oauth-protected-resource${u.pathname === '/' ? '' : u.pathname}`, { ...opts, headers: { accept: 'application/json' }, maxBytes: 200_000 });
      const iss = new URL(JSON.parse(pr.text).authorization_servers?.[0]);
      const m = await discoverOAuth(rawUrl, { ...opts, allowHosts: [u.hostname, iss.hostname] });
      return { code: 'auth_required', data: { a: 'oauth', pkce: true, dcr: !!m.registration_endpoint, issuer: iss.hostname.slice(0, 80) } };
    } catch { return { code: 'auth_required', data: { a: 'key' } }; }
  }
}

/**
 * Catalog-Health-Check (ADR-CATALOG-005): ruft die Quellen eines Catalogs (auch deaktivierte) lesend ab und meldet je Quelle Status, Format,
 * Zuordnung (Einträge ohne Datum/URL), Duplikate, Aktualität (neuester Eintrag), Antwortzeit und Schema-Drift. Ändert nichts, lädt nichts hoch.
 */
export async function catalogCheck(catalogs, key, sourceId, o = {}) {
  const cat = await catalogs.find(key);
  if (!cat) return { code: 'unknown_catalog' };
  const list = (cat.definition?.sources ?? []).filter((s) => !sourceId || s.id === sourceId).slice(0, 14);
  if (!list.length) return { code: 'unknown_source' };
  const prev = catalogs.shapes();
  const rows = await Promise.all(list.map(async (s) => {
    const lt = lookupTarget(s, ''); // Lookup-Quelle: Prüfung mit der Beispielkennung des Typs
    if (lt?.code) return { i: s.id.slice(0, 24), c: lt.code, n: 0, t: 0, m: 0 };
    const r = await runSource(lt ? { ...s, url: lt.url } : s, { fetchOpts: o, prevShape: lt ? null : (prev[`${key}/${s.id}`] ?? null), retries: lt ? 0 : 2 });
    const dates = r.records.map((x) => x.published_at ?? x.updated_at).filter(Boolean).sort();
    return { i: s.id.slice(0, 24), c: r.code, n: r.records.length, t: r.total, ...(dates.length ? { d: dates.at(-1).slice(0, 10) } : {}), ...(r.records.filter((x) => !x.published_at && !x.updated_at).length ? { nd: r.records.filter((x) => !x.published_at && !x.updated_at).length } : {}),
      ...(r.records.filter((x) => !x.canonical_url).length ? { nu: r.records.filter((x) => !x.canonical_url).length } : {}), ...(r.dups ? { du: r.dups } : {}), ...(r.filtered ? { fi: r.filtered } : {}), ...(r.drift ? { x: 1 } : {}), m: r.ms };
  }));
  while (JSON.stringify({ s: rows }).length > 1900 && rows.length > 1) rows.pop();
  return { code: rows.every((x) => x.c === 'ok' && x.n > 0) ? 'ok' : 'partial', data: { s: rows } };
}

/** @param {{type:string}} p @param {{central?:any, queueFor?:Function, gateway?:any, now?:()=>number, fetchOpts?:object}} ctx @returns {Promise<{code:string,data?:object}>} */
export async function runProbe(p, ctx = {}) {
  switch (p?.type) {
    case 'secret': // nur vorhanden/nicht vorhanden
      if (!SECRET_REF.test(String(p.ref ?? '')) || /^(sk|pk|key|token|ghp|xox)[-_]/i.test(p.ref) || /\d{8,}/.test(p.ref)) return { code: 'bad_ref' };
      return { code: 'ok', data: { present: !!ctx.central?.secretPresent?.(p.ref) } };
    case 'feed': {
      const r = await discoverFeed(String(p.url ?? ''), ctx.fetchOpts ?? {});
      if (r.code !== 'ok') return { code: r.code };
      const d = r.data; return { code: 'ok', data: { feeds: (d.feeds ?? []).slice(0, 3).map((f) => f.url).map((u) => String(u).slice(0, 120)), title: d.title ?? '', count: d.count ?? 0, preview: (d.preview ?? []).slice(0, 3).map((x) => x.title) } };
    }
    case 'azure': {
      const az = ctx.central?.azureConfig?.();
      if (!az?.queue || !az.client_id) return { code: 'not_configured' };
      const q = await ctx.queueFor?.(az);
      if (!q) return { code: 'no_certificate' };
      try { await q.peek(); return { code: 'ok', data: { account: az.account, queue: az.queue } }; } catch (e) { return { code: e.code ?? 'error' }; }
    }
    case 'mcp': {
      if (p.url) return /^[a-z0-9][a-z0-9_-]{1,39}$/.test(String(p.name ?? '')) ? mcpUrlProbe(p.name, String(p.url), ctx.fetchOpts ?? {}) : { code: 'invalid' };
      if (ctx.gateway && !p.server) return mcpInventory(ctx.gateway); // ohne Kennung: alle lokalen Server abfragen (Auswahl-Metadaten)
      if (!ctx.gateway || !/^[a-z0-9_-]{1,40}$/.test(String(p.server ?? ''))) return { code: 'unsupported' };
      try { const r = await ctx.gateway.discover(p.server); return { code: 'ok', data: { added: r.added, relocked: r.relocked, tools: ctx.gateway.registry.list().filter((t) => t.server === p.server).length } }; } catch (e) { return { code: /Anmeldung/.test(String(e.message)) ? 'auth_required' : 'error' }; }
    }
    case 'catalog':
      if (!ctx.catalogs || !/^[a-z0-9][a-z0-9.-]{2,59}$/.test(String(p.catalog ?? '')) || (p.source != null && !/^[a-z0-9][a-z0-9-]{1,39}$/.test(String(p.source)))) return { code: 'unsupported' };
      if (p.mode === 'enrich_test') { // Testlabor der Anreicherung: nur lesend, ohne Speichern
        if (!/^[a-z][a-z0-9-]{1,38}$/.test(String(p.rule ?? '')) || (p.url != null && !/^https:\/\/[^\s]{4,300}$/.test(String(p.url)))) return { code: 'unsupported' };
        const cat = await ctx.catalogs.find(p.catalog); if (!cat) return { code: 'unknown_catalog' };
        return enrichTest(cat, { rule: p.rule, url: p.url }, ctx.fetchOpts ?? {});
      }
      if (p.mode === 'fields' || p.mode === 'preview') { // Rule Builder (ADR-CATALOG-004): Quelle zwingend angeben
        if (!p.source) return { code: 'unsupported' };
        const cat = await ctx.catalogs.find(p.catalog); const src = cat?.definition?.sources?.find((x) => x.id === p.source);
        if (!src) return { code: cat ? 'unknown_source' : 'unknown_catalog' };
        const key = typeof p.key === 'string' && /^[A-Za-z0-9-]{3,40}$/.test(p.key) ? p.key : '';
        return p.mode === 'fields' ? discoverFields(src, ctx.fetchOpts ?? {}, key) : previewRules(src, p.stored ? (src.rules ?? {}) : (p.rules ?? {}), ctx.fetchOpts ?? {}, key);
      }
      return catalogCheck(ctx.catalogs, p.catalog, p.source, ctx.fetchOpts ?? {});
    case 'schedule': { // Vorschau der nächsten Läufe; ändert nichts
      const v = validateSchedule(p.schedule);
      if (!v.ok) return { code: 'invalid', data: { errors: v.errors.slice(0, 3) } };
      const runs = []; let t = (ctx.now ?? Date.now)();
      for (let i = 0; i < 3; i++) { const n = nextFire(v.schedule, t); if (n == null) break; runs.push(iso(n)); t = n; }
      return { code: 'ok', data: { next: runs } };
    }
    default: return { code: 'unsupported' };
  }
}
