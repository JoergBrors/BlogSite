// Feld-Discovery und Regelvorschau für den Rule Builder (ADR-CATALOG-004): lesend, nur Feldnamen und kurze Beispielwerte, nichts wird gespeichert.
import { governedFetch } from '../gateway/fetch-governor.mjs';
import { parseSource } from './adapters.mjs';
import { runSource, MAX_BODY } from './engine.mjs';
import { KEY_TYPES, buildUrl } from './lookup.mjs';

/** Lookup-Quelle: Adresse mit Testkennung (Standard: Beispielkennung des Typs); null = keine Lookup-Quelle, 'invalid_key' bei falscher Form. */
export function lookupTarget(source, key) {
  if (!source.lookup) return null;
  const t = KEY_TYPES[source.lookup.keyType]; if (!t) return { code: 'invalid_key' };
  const k = t.norm(String(key || source.lookup.sample || t.sample).trim());
  const url = buildUrl(source, [k]); return url ? { url, key: k } : { code: 'invalid_key' };
}

/** Pfade zu Listen von Objekten in einem JSON-Dokument (höchstens Tiefe 3), für die Auswahl „Pfad zur Eintragsliste“. */
export function listPaths(j) {
  if (Array.isArray(j)) return [''];
  const out = [];
  const walk = (o, p, d) => { if (!o || typeof o !== 'object' || d > 3) return; for (const [k, v] of Object.entries(o)) { if (!/^[A-Za-z0-9_-]{1,40}$/.test(k)) continue; const q = p ? `${p}.${k}` : k; if (Array.isArray(v) && v.length && v.every((x) => x && typeof x === 'object')) out.push(q); else if (v && typeof v === 'object' && !Array.isArray(v)) walk(v, q, d + 1); } };
  walk(j, '', 0); return out.slice(0, 10);
}

/** Flache Feldpfade samt Beispielwert (a.b, a[0].c); Objekte/Arrays werden aufgelöst, nur Skalare als Beispiel. */
export function flattenFields(items, { maxFields = 30, maxDepth = 3 } = {}) {
  const seen = new Map();
  const walk = (o, p, d) => {
    if (o == null) return;
    if (Array.isArray(o)) { if (d <= maxDepth && o.length) { if (o.every((x) => x == null || typeof x !== 'object')) { if (!seen.has(p)) seen.set(p, o.slice(0, 3).join(', ')); } walk(o[0], `${p}[0]`, d + 1); } return; }
    if (typeof o === 'object') { if (d > maxDepth) return; for (const [k, v] of Object.entries(o)) if (/^[A-Za-z0-9_:-]{1,40}$/.test(k)) walk(v, p ? `${p}.${k}` : k, d + 1); return; }
    if (p && !seen.has(p)) seen.set(p, String(o));
  };
  for (const it of items.slice(0, 5)) walk(it, '', 0);
  return [...seen].slice(0, maxFields).map(([p, v]) => ({ p, v: String(v).replace(/\s+/g, ' ').slice(0, 30) }));
}

/** @returns {Promise<{code:string, data?:object}>} Felder der Quelle + Kandidaten für den Listenpfad (JSON) */
export async function discoverFields(source, fetchOpts = {}, key = '') {
  const lt = lookupTarget(source, key); if (lt?.code) return { code: lt.code };
  if (lt) source = { ...source, url: lt.url };
  let u; try { u = new URL(source.url); } catch { return { code: 'invalid' }; }
  let r;
  try { r = await governedFetch(source.url, { purpose: 'discovery', allowHosts: [u.hostname, u.hostname.startsWith('www.') ? u.hostname.slice(4) : 'www.' + u.hostname], timeoutMs: 15000, maxBytes: MAX_BODY, headers: { 'accept-encoding': 'gzip, br' }, ...fetchOpts }); }
  catch (e) { return { code: e?.code === 'robots_disallowed' ? 'robots_disallowed' : /Erlaubnisliste|gesperrt|Nur HTTPS/.test(String(e.message)) ? 'blocked' : 'network' }; }
  if (r.status >= 400) return { code: r.status === 429 ? 'rate_limited' : `http_${r.status}` };
  let rules = { ...(source.rules ?? {}) }, lists = [];
  if (source.type === 'json') {
    let j; try { j = JSON.parse(r.text); } catch { return { code: 'format' }; }
    lists = listPaths(j); if (!rules.items && lists.length && !Array.isArray(j)) rules.items = lists[0];
  }
  let parsed; try { parsed = parseSource(source.type, r.text, source.lookup ? { ...rules, single: true } : rules); } catch (e) { return { code: e.code ?? 'format' }; }
  const fields = flattenFields(parsed.items);
  const out = { n: parsed.items.length, ...(source.type === 'json' ? { l: rules.items ?? '', ls: lists } : {}), f: fields };
  while (JSON.stringify(out).length > 1900 && out.f.length > 3) out.f.pop();
  return { code: parsed.items.length ? 'ok' : 'empty', data: out };
}

/** Regelvorschau: die Quelle mit den vorgeschlagenen (noch nicht gespeicherten) Regeln, die ersten Ergebnisse. */
export async function previewRules(source, rules, fetchOpts = {}, key = '') {
  const lt = lookupTarget(source, key); if (lt?.code) return { code: lt.code };
  const r = await runSource({ ...source, ...(lt ? { url: lt.url } : {}), rules }, { fetchOpts, retries: lt ? 0 : 2 });
  if (r.code !== 'ok') return { code: r.code, ...(lt ? { data: { q: lt.url.replace(/^https:\/\//, '').slice(0, 160), k: lt.key, m: r.ms } } : {}) };
  const rec = r.records.slice(0, 4).map((x) => ({ t: x.title.slice(0, 60), ...(x.published_at ? { d: x.published_at.slice(0, 10) } : {}), i: x.external_id.slice(0, 40), ...(x.canonical_url ? { u: 1 } : {}) }));
  const first = r.records[0];
  const out = { n: r.records.length, t: r.total, fi: r.filtered, du: r.dups, iv: r.invalid, r: rec, ...(lt ? { q: lt.url.replace(/^https:\/\//, '').slice(0, 160), k: lt.key, m: r.ms } : {}),
    ...(first?.attributes ? { a: Object.entries(first.attributes).slice(0, 8).map(([k, v]) => `${k}=${String(v).slice(0, 30)}`) } : {}), ...(r.records.some((x) => x.evidence?.length) ? { e: r.records.reduce((n, x) => n + (x.evidence?.length ?? 0), 0), ev: [...new Set(r.records.flatMap((x) => x.evidence ?? []))].slice(0, 3).map((x) => x.replace(/^https:\/\//, '').slice(0, 70)) } : {}) };
  while (JSON.stringify(out).length > 1900 && out.r.length > 1) out.r.pop();
  return { code: r.records.length ? 'ok' : 'empty', data: out };
}
