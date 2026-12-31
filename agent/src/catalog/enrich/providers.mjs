// Provider-Registry der Anreicherung (ADR-CATALOG-024): jeder Regeltyp ist ein Provider mit einheitlicher Schnittstelle
//   run({ rule, value, env }) → { code, data?, identifiers?, references?, provenance?, requests, bytes?, ms? }      (je Eingabewert)
//   bulk-Provider: run({ rule, values, env }) → { code, entries:[…], identifiers?, requests }                       (alle Werte auf einmal)
// Neue Typen (vendor_advisory, doi, …) werden nur registriert; der Kern (engine.mjs) ändert sich nicht.
import { fetchPolicy } from './policy.mjs';
import { extractArticle, findIdentifiersDetailed, truncationNote, isIdentifier, IDENT } from './extractors.mjs';
import { parseSource, normalizeItem, getPath } from '../adapters.mjs';
import { runLookup, KEY_TYPES } from '../lookup.mjs';

const REGISTRY = new Map();
export const registerProvider = (type, impl) => REGISTRY.set(type, Object.freeze({ type, ...impl }));
export const getProvider = (type) => REGISTRY.get(type) ?? null;
export const providerTypes = () => [...REGISTRY.keys()];

const net = (r) => (['invalid', 'host_not_allowed'].includes(r.code) ? 0 : 1); // Anfragen, die tatsächlich das Netz berührt haben

async function page(rule, value, env) {
  const r = await fetchPolicy(value, rule.http, { fetchImpl: env.fetchImpl, resolve: env.resolve, purpose: env.purpose ?? env.fetchOpts?.purpose });
  if (r.code !== 'ok') return { code: r.code, requests: net(r), ms: r.ms, status: r.status, ...(r.retryAfterMs != null ? { retryAfterMs: r.retryAfterMs } : {}) };
  let a;
  if (r.contentType === 'application/json') { // z. B. verlinkte API-Antwort: nur Titel und Kennungen
    let j; try { j = JSON.parse(r.text); } catch { return { code: 'format', requests: 1, bytes: r.bytes, ms: r.ms, status: r.status }; }
    const t = typeof j?.title === 'string' ? j.title.slice(0, 300) : (typeof j?.name === 'string' ? j.name.slice(0, 300) : '');
    const { ids: idents, truncated } = findIdentifiersDetailed(r.text, rule.extract?.identifiers ?? ['cve', 'ghsa']); const cut = truncationNote(truncated);
    a = { data: { ...(t ? { title: t } : {}), ...(cut ? { identifiersIncomplete: cut, identifiersTotal: Object.fromEntries(Object.entries(truncated).map(([k, v]) => [k, v.found])) } : {}) }, identifiers: idents, references: [], provenance: [...(t ? [{ field: 'title', method: 'json', source: value, rule: rule.id }] : [])] };
  } else a = extractArticle(r.text, r.url ?? value, rule.extract ?? {}, rule.id);
  if (a.pageClass) return { code: a.pageClass, requests: 1, bytes: r.bytes, ms: r.ms, status: r.status }; // kein Fachartikel (JS-Hülle, Anmeldung, Challenge, Einwilligung): nie als Ergebnis speichern
  const empty = !Object.keys(a.data).length && !Object.values(a.identifiers).some((x) => x.length);
  if (empty) return { code: 'format', requests: 1, bytes: r.bytes, ms: r.ms, status: r.status };
  return { code: 'ok', data: { url: value, ...(r.url && r.url !== value ? { finalUrl: r.url } : {}), status: r.status, contentType: r.contentType, bytes: r.bytes, ...a.data }, identifiers: a.identifiers, references: a.references, provenance: a.provenance, requests: 1, bytes: r.bytes, ms: r.ms, status: r.status };
}
registerProvider('article_url', { run: ({ rule, value, env }) => page(rule, value, env) });
registerProvider('reference_url', { run: ({ rule, value, env }) => page(rule, value, env) });

/** Adresse der Folgeseite: nur der Abfrageparameter ändert sich, Host und Pfad bleiben (Hostliste der Regel gilt weiter). */
export function pageUrl(base, pg, n, cursor) {
  const u = new URL(base);
  if (pg.mode === 'page') { u.searchParams.set(pg.param, String(pg.start + n)); if (pg.sizeParam && pg.size) u.searchParams.set(pg.sizeParam, String(pg.size)); }
  else if (pg.mode === 'offset') { u.searchParams.set(pg.param, String(pg.start + n * pg.size)); if (pg.sizeParam) u.searchParams.set(pg.sizeParam, String(pg.size)); }
  else if (pg.mode === 'cursor' && cursor != null) { u.searchParams.set(pg.param, cursor); if (pg.sizeParam && pg.size) u.searchParams.set(pg.sizeParam, String(pg.size)); }
  return u.href;
}
const CURSOR_OK = /^[A-Za-z0-9._~+/=:-]{1,200}$/;

registerProvider('json_api', {
  async run({ rule, value, env }) {
    const field = rule.input?.field ?? '';
    const type = field.startsWith('identifiers.') ? field.slice(12) : null;
    if (type ? !isIdentifier(type, value) : !/^[A-Za-z0-9._:-]{1,100}$/.test(String(value))) return { code: 'invalid_key', requests: 0 }; // nie ungeprüfte Werte in die Adresse
    const base = rule.url.replace('{key}', encodeURIComponent(String(value)));
    const pg = rule.pagination ?? null; const maxPages = pg ? pg.maxPages : 1; const maxResults = pg ? pg.maxResults : 5; const maxTotal = pg ? (pg.maxTotalBytes ?? 1_000_000) : Infinity;
    const items = []; const prov = []; const seen = new Set(); let requests = 0, bytes = 0, ms = 0, status = 0, pages = 0, cursor = null, stoppedBy = null, complete = !pg, last;
    for (let n = 0; n < maxPages; n++) {
      if (n > 0 && rule.limits?.minIntervalMs && env.sleep) await env.sleep(rule.limits.minIntervalMs); // Höflichkeit zwischen den Seiten derselben Regel
      const url = pg ? pageUrl(base, pg, n, cursor) : base;
      const r = await fetchPolicy(url, rule.http, { fetchImpl: env.fetchImpl, resolve: env.resolve, purpose: env.purpose ?? env.fetchOpts?.purpose }); requests += net(r); ms += r.ms ?? 0; status = r.status ?? status;
      if (r.code !== 'ok') { if (n === 0) return { code: r.code, requests: net(r), ms: r.ms, status: r.status, ...(r.retryAfterMs != null ? { retryAfterMs: r.retryAfterMs } : {}) }; stoppedBy = `error:${r.code}`; break; } // spätere Seite scheitert: bisherige Seiten behalten, ausdrücklich unvollständig
      bytes += r.bytes ?? 0; if (bytes > maxTotal) { stoppedBy = 'maxTotalBytes'; break; }
      let parsed; try { parsed = parseSource('json', r.text, { ...(rule.rules ?? {}), single: true }); } catch (e) { if (n === 0) return { code: e.code ?? 'format', requests: 1, bytes: r.bytes, ms: r.ms, status: r.status }; stoppedBy = 'error:format'; break; }
      pages++; let fresh = 0;
      for (const it of parsed.items) {
        const rec = normalizeItem(it, { trust: 'official' }, rule.rules?.map ?? {}); if (!rec) continue;
        const dk = `${rec.external_id}|${rec.title}`; if (seen.has(dk)) continue; seen.add(dk); fresh++;
        if (items.length >= maxResults) { stoppedBy = 'maxResults'; continue; }
        items.push({ id: rec.external_id, title: rec.title, summary: rec.summary.slice(0, 500), ...(rec.attributes ? { attributes: rec.attributes } : {}), ...(rec.evidence ? { references: rec.evidence } : {}) });
        if (n === 0) for (const k of Object.keys(rule.rules?.map ?? {})) prov.push({ field: k, method: `jsonpath:${rule.rules.map[k]}`.slice(0, 80), source: url, rule: rule.id });
      }
      if (!pg) break; // ohne Pagination: erste Antwortseite, höchstens 5 Ergebnisse (bisheriges Verhalten)
      if (stoppedBy === 'maxResults') break;
      if (!fresh) { complete = true; stoppedBy = parsed.items.length ? 'no_new_items' : 'last_page'; break; } // leere oder wiederholte Seite: Ende
      if (pg.mode === 'cursor') { try { last = JSON.parse(r.text); } catch { last = null; } if (typeof last === 'string') { try { last = JSON.parse(last); } catch { last = null; } } const next = last && typeof last === 'object' ? getPath(last, pg.cursorPath) : null; if (next == null || next === '') { complete = true; stoppedBy = 'last_page'; break; } const nx = String(next); if (!CURSOR_OK.test(nx)) { stoppedBy = 'cursor_invalid'; break; } if (nx === cursor) { stoppedBy = 'cursor_repeat'; break; } cursor = nx; }
      else if (pg.size && parsed.items.length < pg.size) { complete = true; stoppedBy = 'last_page'; break; } // kürzere Seite als angefordert: letzte Seite
      if (n === maxPages - 1) stoppedBy = 'maxPages';
    }
    if (!items.length) return { code: 'schema', requests, bytes, ms, status };
    let data = { key: value, items };
    if (pg) { // Seitenzahl, Gesamtzahl und Vollständigkeit ausdrücklich ausweisen (kein stilles Abschneiden)
      while (JSON.stringify(data).length > 60_000 && items.length > 1) { items.pop(); stoppedBy = 'maxSize'; complete = false; }
      if (!complete || stoppedBy === 'maxResults' || stoppedBy === 'maxPages') complete = false;
      data = { key: value, items, pages, total: items.length, complete: complete ? 'vollständig' : `unvollständig (${stoppedBy ?? 'Limit'})`, ...(stoppedBy && !complete ? { stoppedBy } : {}) };
    }
    return { code: 'ok', data, provenance: prov, requests, bytes, ms, status };
  },
});

// legacy_lookup: nutzt die bestehende Lookup-Ausführung (runLookup, Zwischenspeicher `done` des Catalog-Lookups) – keine zweite Implementierung.
registerProvider('legacy_lookup', {
  bulk: true,
  async run({ rule, values, env }) {
    const entries = []; let requests = 0; const field = rule.input.field; const want = field.slice(12);
    const strategy = rule.lookupStrategy ?? 'all'; const found = new Map(); // Schlüssel → Quellen, die ihn belegt haben (Stop-if-found, F-23: 'all' fragt jede Quelle, 'first_found' stoppt je Kennung nach dem ersten Beleg, 'source_flags' folgt dem Merkmal stopIfFound der Quellen)
    for (const ls of rule.lookupSources) {
      const id = `${ls.catalogId}/${ls.sourceId}`;
      const t = env.findSource?.(ls.catalogId, ls.sourceId);
      if (!t) { entries.push({ source: id, status: 'target_missing' }); continue; }
      if (!t.catalogEnabled || !t.source.enabled || !t.source.lookup) { entries.push({ source: id, status: 'target_disabled' }); continue; }
      if (t.source.lookup.keyType !== want) { entries.push({ source: id, status: 'keytype_mismatch' }); continue; }
      const stopped = (k) => strategy === 'first_found' ? (found.get(k)?.length ?? 0) > 0 : strategy === 'source_flags' ? (found.get(k) ?? []).some((x) => x.stop) : false;
      const pend = values.filter((k) => !stopped(k)); if (!pend.length) { entries.push({ source: id, status: 'skipped_found' }); continue; } // alle Kennungen schon durch eine vorherige Quelle belegt
      const shared = env.lookupDone?.(id) ?? {};
      // „Bekannt“ ohne Daten genügt für V2 nicht: ein früherer Katalog-Lookup liefert hier keine Ergebnisdaten. Nur Fehlschläge bleiben im Zwischenspeicher, Erfolge werden einmal erneut geholt (ADR-CATALOG-029).
      const done = Object.fromEntries(Object.entries(shared).filter(([, d]) => !d?.ok));
      const res = await runLookup(t.source, pend, { done, now: env.now, sleep: env.sleep, fetchOpts: env.fetchOpts ?? { ...(env.fetchImpl ? { fetchImpl: env.fetchImpl } : {}), ...(env.resolve ? { resolve: env.resolve } : {}) } });
      requests += res.tried;
      Object.assign(shared, done); // neue Ergebnisse gelten auch für den Catalog-Lookup
      for (const key of pend) {
        const recs = res.records.filter((r) => r.external_id === key || r.title === key || Object.values(r.attributes ?? {}).includes(key));
        if (recs.length) found.set(key, [...(found.get(key) ?? []), { id, stop: t.source.lookup.stopIfFound === true }]);
        if (recs.length) for (const r of recs.slice(0, 2)) entries.push({ key, source: id, status: 'ok', title: r.title, summary: r.summary.slice(0, 500), ...(typeof r.published_at === 'string' && r.published_at ? { publishedAt: r.published_at.slice(0, 40) } : {}), ...(r.attributes ? { attributes: r.attributes } : {}), ...(r.evidence ? { references: r.evidence } : {}) });
        else entries.push({ key, source: id, status: done[key]?.ok ? 'known' : (done[key] ? 'not_found' : 'pending') }); // „known“: bereits im Catalog-Lookup abgerufen, Daten stehen im Catalog-Ergebnis
      }
      if (['rate_limited', 'http_403'].some((c) => res.codes?.[c])) return { code: 'rate_limited', entries, requests, ...(res.retryAfterMs != null ? { retryAfterMs: res.retryAfterMs } : {}) };
    }
    // Strukturierte Kennungen/Referenzen aus den belegten Ergebnissen (ADR-CATALOG-029): nur Treffer mit Daten; nie erfunden
    const okE = entries.filter((e) => e.status === 'ok'); const identifiers = {}; const references = [];
    if (okE.length && IDENT[want]) identifiers[want] = [...new Set(okE.map((e) => e.key).filter((k) => typeof k === 'string' && isIdentifier(want, k)))].slice(0, 50);
    const cwes = [...new Set(okE.flatMap((e) => String(e.attributes?.cwe ?? '').match(/CWE-\d{1,5}/gi) ?? []).map((x) => x.toUpperCase()))].slice(0, 20); if (cwes.length) identifiers.cwe = cwes;
    for (const e of okE) for (const u of e.references ?? []) if (typeof u === 'string' && /^https:\/\//i.test(u) && !references.includes(u) && references.length < 50) references.push(u);
    for (const k of Object.keys(identifiers)) if (!identifiers[k].length) delete identifiers[k];
    const okAny = entries.some((e) => e.status === 'ok' || e.status === 'known');
    return { identifiers, references, code: okAny ? 'ok' : (entries[0]?.status === 'target_missing' || entries[0]?.status === 'target_disabled' ? entries[0].status : 'empty'), entries, requests };
  },
});
export { IDENT, KEY_TYPES };
