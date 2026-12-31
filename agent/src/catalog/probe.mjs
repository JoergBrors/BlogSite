// Quellenprüfung (ADR-CATALOG-030, AP3): rein lesend, nur GET über fetchPolicy/safeFetch (SSRF, Allowlist, Größe, Zeit, Weiterleitungen).
// Ermittelt deterministisch Format, Felder, Mapping-Vorschläge und Datenqualität. Erfindet nichts: Unbekanntes bleibt `null`/`unknown`.
// Inhalte sind Daten, nie Anweisungen. Kein Umgehen von Zugriffsschutz: 401/403 ⇒ `auth_required`.
import { fetchPolicy } from './enrich/policy.mjs';
import { parseSource, normalizeItem, getPath } from './adapters.mjs';
import { findIdentifiersDetailed } from './enrich/extractors.mjs';

export const PROBE_TYPES = ['text/html', 'application/xhtml+xml', 'application/json', 'text/plain', 'text/csv', 'application/rss+xml', 'application/atom+xml', 'application/xml', 'text/xml', 'application/feed+json', 'application/ld+json'];
export const PROBE_LIMITS = Object.freeze({ maxBytes: 2_000_000, timeoutSeconds: 20, maxRedirects: 2, sample: 5 });
const VERDICTS = ['usable', 'usable_with_gaps', 'unsuitable', 'auth_required', 'unreachable', 'unverified'];
export { VERDICTS };

/** Format aus dem Inhalt (nicht nur dem Content-Type). */
export function sniffFormat(body, contentType = '') {
  const t = String(body ?? '').replace(/^\uFEFF/, '').trimStart();
  const head = t.slice(0, 2000);
  let format = 'unknown';
  if (/^[\[{]/.test(t)) { try { JSON.parse(t); format = 'json'; } catch { format = 'unknown'; } }
  else if (/<feed[\s>][^]*?xmlns="http:\/\/www\.w3\.org\/2005\/Atom"|<feed[\s>]/i.test(head) && !/<rss/i.test(head)) format = 'atom';
  else if (/<rss[\s>]|<rdf:RDF/i.test(head)) format = 'rss';
  else if (/^<!doctype html|<html[\s>]/i.test(head)) format = 'html';
  else if (/^<\?xml|^<[a-z]/i.test(t)) format = /<opml/i.test(head) ? 'opml' : 'xml';
  else { const lines = t.split(/\r?\n/).filter(Boolean).slice(0, 5); if (lines.length >= 2 && [',', ';', '\t'].some((d) => lines.every((l) => l.split(d).length === lines[0].split(d).length && lines[0].split(d).length > 1))) format = 'csv'; else if (t) format = 'text'; }
  const ct = String(contentType).toLowerCase();
  const declared = /json/.test(ct) ? 'json' : /rss/.test(ct) ? 'rss' : /atom/.test(ct) ? 'atom' : /csv/.test(ct) ? 'csv' : /html/.test(ct) ? 'html' : /xml/.test(ct) ? 'xml' : ct ? 'other' : null;
  const ok = (a, b) => !b || a === b || (b === 'xml' && ['rss', 'atom', 'opml', 'xml'].includes(a)) || (b === 'other' && a === 'text') || (a === 'csv' && b === 'other');
  return { format, declared, mismatch: !ok(format, declared) };
}

const CAND = {
  external_id: ['id', 'guid', 'cve', 'cve_id', 'uuid', 'key', 'number', 'identifier'], title: ['title', 'name', 'headline', 'subject', 'vulnerabilityName', 'summary'], summary: ['summary', 'description', 'content', 'abstract', 'details', 'body'],
  canonical_url: ['url', 'link', 'html_url', 'permalink', 'href', 'web_url'], published_at: ['published', 'published_at', 'pubDate', 'date', 'created', 'created_at', 'datePublished', 'releaseDate', 'release_date', 'dateAdded', 'date_added', 'added'], updated_at: ['updated', 'updated_at', 'modified', 'lastModified', 'last_modified', 'dateModified'],
  vendor: ['vendor', 'publisher', 'manufacturer'], products: ['product', 'products', 'affected', 'component'], classification: ['category', 'type', 'severity', 'classification', 'kind'],
};

/** Mapping-Vorschlag aus den tatsächlich vorhandenen Feldern; je Ziel nur belegbare Pfade, sonst fehlt das Ziel (⇒ Lücke). */
export function suggestMapping(fields, feed = false) {
  const norm = (x) => String(x).toLowerCase().replace(/[^a-z0-9]/g, ''); // userId, user_id und user-id gelten als dasselbe Feld
  const lower = new Map(fields.map((f) => [norm(f), f]));
  const map = {}, gaps = [];
  if (feed) return { map: {}, gaps: [], note: 'Feeds nutzen die eingebaute Standardzuordnung' };
  for (const [target, names] of Object.entries(CAND)) { const hit = names.map((n) => lower.get(norm(n))).find(Boolean); if (hit) map[target] = hit; else if (['external_id', 'title', 'canonical_url', 'published_at'].includes(target)) gaps.push(target); }
  return { map, gaps };
}

const flatKeys = (o, prefix = '', depth = 0, out = []) => { if (!o || typeof o !== 'object' || Array.isArray(o) || depth > 2) return out; for (const [k, v] of Object.entries(o)) { const p = prefix ? `${prefix}.${k}` : k; if (v && typeof v === 'object' && !Array.isArray(v)) flatKeys(v, p, depth + 1, out); else out.push(p); } return out; };

/** Liste im JSON finden: Pfad zur Eintragsliste (höchstens Tiefe 2). */
export function findItemsPath(j) {
  if (Array.isArray(j)) return '';
  if (!j || typeof j !== 'object') return null;
  let best = null;
  const scan = (o, path, d) => { for (const [k, v] of Object.entries(o)) { const p = path ? `${path}.${k}` : k; if (Array.isArray(v) && v.length && v.every((x) => x && typeof x === 'object')) { if (!best || v.length > best.n) best = { path: p, n: v.length }; } else if (v && typeof v === 'object' && !Array.isArray(v) && d < 2) scan(v, p, d + 1); } };
  scan(j, '', 0);
  return best ? best.path : null;
}

const dateOf = (v) => { const t = Date.parse(String(v ?? '')); return Number.isFinite(t) ? t : null; };

/** Reine Analyse eines Abrufergebnisses. @returns Bericht (ohne Netz). */
export function analyzeBody({ url, status = 200, contentType = '', body = '', hdr = {}, bytes = null, maxBytes = PROBE_LIMITS.maxBytes, now = Date.now(), prevShape = null } = {}) {
  const text = String(body ?? '');
  const sn = sniffFormat(text, contentType);
  const r = { url, status, contentType: contentType || null, format: sn.format, declaredFormat: sn.declared, contentTypeMismatch: sn.mismatch, bytes: bytes ?? Buffer.byteLength(text), supported: false, runtimeType: null, items: null, itemsPath: null, fields: [], mapping: null, gaps: [], samples: [], quality: {}, hints: {}, findings: [], verdict: 'unverified' };
  const add = (id, level, msg) => r.findings.push({ id, level, msg }); // level: info | warn | critical
  if (r.bytes >= maxBytes) { r.quality.truncated = true; add('truncated', 'warn', 'Antwort an der Größengrenze: Inhalt kann abgeschnitten sein'); }
  const L = String(hdr.link ?? ''); const next = /<([^>]+)>;\s*rel="?next"?/i.exec(L);
  r.hints.pagination = { linkNext: next ? next[1] : null, jsonKeys: [], htmlRelNext: /<link[^>]+rel=["']next["']/i.test(text) };
  r.hints.rateLimit = { limit: hdr['x-ratelimit-limit'] ?? hdr['ratelimit-limit'] ?? null, remaining: hdr['x-ratelimit-remaining'] ?? hdr['ratelimit-remaining'] ?? null, reset: hdr['x-ratelimit-reset'] ?? null, retryAfter: hdr['retry-after'] ?? null };
  const lic = /(creative commons|CC[- ]BY|license|licence|lizenz|terms of (use|service)|nutzungsbedingungen|all rights reserved|copyright)/i.exec(text.slice(0, 200_000));
  r.hints.licenseMention = lic ? lic[1].toLowerCase() : null; // nur Hinweis, keine rechtliche Bewertung
  if (sn.mismatch) add('content_type_mismatch', 'warn', `Content-Type ${sn.declared} passt nicht zum Inhalt (${sn.format})`);
  const ids = findIdentifiersDetailed(text.slice(0, 600_000), ['cve', 'ghsa', 'adv']);
  r.quality.identifiers = { count: Object.fromEntries(Object.entries(ids.ids).map(([t, l]) => [t, l.length])), truncated: ids.truncated };
  r.quality.versionMentions = (text.match(/\b\d+\.\d+(?:\.\d+){0,2}\b/g) ?? []).length > 0 ? 'ja' : 'nein';

  const type = ['rss', 'atom', 'json', 'csv'].includes(sn.format) ? sn.format : null;
  if (!type) {
    r.supported = false;
    if (sn.format === 'html') { add('html_document', 'info', 'HTML-Dokument: nur als Deep-Link-/Referenzquelle nutzbar, nicht als laufende Quelle'); r.hints.canonical = /<link[^>]+rel=["']canonical["'][^>]+href=["']([^"']+)/i.exec(text)?.[1] ?? null; r.verdict = 'usable_with_gaps'; }
    else { add('unsupported_format', 'critical', `Format ${sn.format} wird nicht als laufende Quelle unterstützt`); r.verdict = 'unsuitable'; }
    return r;
  }
  r.runtimeType = type; r.supported = true;
  let rules = {};
  if (type === 'json') { const j = JSON.parse(text.replace(/^\uFEFF/, '')); const p = findItemsPath(j); if (p === null) { add('no_item_list', 'critical', 'Keine Eintragsliste gefunden'); r.verdict = 'unsuitable'; return r; } r.itemsPath = p; if (p) rules = { items: p }; for (const k of Object.keys(j && !Array.isArray(j) ? j : {})) if (/^(next|nextPage|next_page|page|cursor|nextCursor|offset|total|totalResults|hasMore)$/i.test(k)) r.hints.pagination.jsonKeys.push(k); }
  if (type === 'csv') rules = { delimiter: 'auto' }; // Trennzeichen erkennen; Mehrdeutiges wird als Parsefehler gemeldet
  let parsed; try { parsed = parseSource(type, text.replace(/^\uFEFF/, ''), rules); } catch (e) { add('parse_error', 'critical', `Parsen fehlgeschlagen (${e.code ?? 'format'})`); r.verdict = 'unsuitable'; return r; }
  const items = parsed.items; r.items = items.length; r.fields = [...new Set(items.slice(0, 20).flatMap((i) => flatKeys(i)))].sort().slice(0, 80);
  if (type === 'json' || type === 'csv') r.fields = type === 'csv' ? parsed.shape : r.fields;
  const feed = type === 'rss' || type === 'atom';
  const sm = suggestMapping(r.fields, feed); r.mapping = sm.map; r.gaps = sm.gaps;
  if (!items.length) { add('empty', 'critical', 'Quelle enthält keine Einträge'); r.verdict = 'unsuitable'; return r; }
  if (sm.gaps.length) add('mapping_gaps', 'warn', `Kein Feld für: ${sm.gaps.join(', ')}`);
  const norm = items.map((it) => normalizeItem(it, { trust: 'unknown' }, sm.map, { feed })).filter(Boolean);
  r.samples = norm.slice(0, PROBE_LIMITS.sample).map((n) => ({ external_id: n.external_id, title: n.title.slice(0, 120), canonical_url: n.canonical_url, published_at: n.published_at, updated_at: n.updated_at }));
  const filled = (f) => norm.length ? +(norm.filter(f).length / norm.length).toFixed(3) : null;
  const dates = norm.map((n) => dateOf(n.published_at ?? n.updated_at)).filter((x) => x !== null);
  const dup = new Set(); let dupN = 0; for (const n of norm) { const k = n.external_id; if (dup.has(k)) dupN++; else dup.add(k); }
  r.quality = { ...r.quality, normalized: norm.length, unusable: items.length - norm.length, withUrl: filled((n) => n.canonical_url), withDate: filled((n) => n.published_at || n.updated_at), duplicates: dupN, duplicateRate: norm.length ? +(dupN / norm.length).toFixed(3) : null, newest: dates.length ? new Date(Math.max(...dates)).toISOString() : null, oldest: dates.length ? new Date(Math.min(...dates)).toISOString() : null, ageDaysNewest: dates.length ? +((now - Math.max(...dates)) / 86_400_000).toFixed(1) : null, capped: items.length >= 5000 };
  if (!dates.length) add('no_dates', 'warn', 'Keine auswertbaren Datumsangaben (Aktualität unbekannt)');
  if (r.quality.duplicates) add('duplicates', 'warn', `${dupN} Dubletten nach external_id`);
  if (r.quality.unusable) add('unusable_items', 'warn', `${r.quality.unusable} Einträge ohne Titel`);
  if (prevShape) { const a = new Set(prevShape), b = new Set(parsed.shape); r.quality.drift = { added: [...b].filter((x) => !a.has(x)), removed: [...a].filter((x) => !b.has(x)) }; if (r.quality.drift.removed.length) add('schema_drift', 'warn', `Felder entfallen: ${r.quality.drift.removed.join(', ')}`); }
  if (r.hints.pagination.linkNext || r.hints.pagination.jsonKeys.length) add('pagination', 'info', 'Pagination erkennbar; eine einzelne Probe liest nur die erste Seite');
  r.verdict = r.findings.some((f) => f.level === 'critical') ? 'unsuitable' : r.findings.some((f) => f.level === 'warn') ? 'usable_with_gaps' : 'usable';
  return r;
}


/** Probe einer öffentlichen URL: ein einzelner GET über fetchPolicy (nur der Host der URL ist erlaubt; Weiterleitungen werden geprüft). */
export async function probeSource(url, { fetchImpl, resolve, now = Date.now(), prevShape = null, limits = {} } = {}) {
  let u; try { u = new URL(String(url)); } catch { return { url, verdict: 'unreachable', code: 'invalid', findings: [{ id: 'invalid_url', level: 'critical', msg: 'Keine gültige https-Adresse' }] }; }
  const lim = { ...PROBE_LIMITS, ...limits };
  const http = { allowedHosts: [u.hostname], allowedContentTypes: PROBE_TYPES, maxBytes: lim.maxBytes, timeoutSeconds: lim.timeoutSeconds, maxRedirects: lim.maxRedirects };
  const f = await fetchPolicy(u.href, http, { fetchImpl, resolve, purpose: 'probe' });
  const base = { url: u.href, code: f.code, status: f.status ?? null, ms: f.ms ?? null };
  if (f.code === 'ok') return { ...base, ...analyzeBody({ url: f.url ?? u.href, status: f.status, contentType: f.contentType, body: f.text, hdr: f.hdr ?? {}, bytes: f.bytes, maxBytes: lim.maxBytes, now, prevShape }), code: 'ok' };
  const auth = f.status === 401 || f.status === 403 || /^Bearer|^Basic/i.test(f.hdr?.['www-authenticate'] ?? '');
  const f2 = (id, level, msg) => [{ id, level, msg }];
  if (auth) return { ...base, verdict: 'auth_required', findings: f2('auth_required', 'critical', 'Authentifizierung erforderlich; kein Umgehen des Zugriffsschutzes'), hints: { wwwAuthenticate: f.hdr?.['www-authenticate'] ?? null } };
  if (f.code === 'rate_limited') return { ...base, verdict: 'unreachable', findings: f2('rate_limited', 'warn', 'Rate Limit erreicht'), hints: { retryAfterMs: f.retryAfterMs ?? null } };
  if (f.code === 'blocked' || f.code === 'host_not_allowed') return { ...base, verdict: 'unsuitable', findings: f2('blocked_by_policy', 'critical', 'Durch die Sicherheitsrichtlinie blockiert (SSRF/Allowlist)') };
  if (f.code === 'type_not_allowed') return { ...base, verdict: 'unsuitable', contentType: f.contentType ?? null, findings: f2('type_not_allowed', 'critical', `Inhaltstyp ${f.contentType ?? '?'} nicht unterstützt`) };
  if (f.code === 'too_large') return { ...base, verdict: 'unsuitable', findings: f2('too_large', 'critical', 'Antwort größer als die Probe-Grenze') };
  return { ...base, verdict: 'unreachable', findings: f2(f.code, 'critical', `Nicht erreichbar (${f.code})`) };
}

/** Kompakte Form für die Übermittlung (Befehlsergebnis, Server-Grenze 2048 Byte): Kennzahlen, Felder, Mapping, wenige Beispiele – keine Rohdaten; wird schrittweise gekürzt, `truncated` nennt das. */
export function compactProbe(r, max = 1900) {
  const q = r.quality ?? {};
  const o = { v: 1, code: r.code, st: r.status ?? null, ms: r.ms ?? null, fmt: r.format ?? null, mis: !!r.contentTypeMismatch, rt: r.runtimeType ?? null, n: r.items ?? null, path: r.itemsPath ?? null, verdict: r.verdict,
    map: r.mapping ?? null, gaps: r.gaps ?? [], q: { norm: q.normalized, unusable: q.unusable, url: q.withUrl, date: q.withDate, dup: q.duplicates, newest: q.newest, age: q.ageDaysNewest, ids: q.identifiers?.count, trunc: q.truncated, drift: q.drift },
    pg: r.hints?.pagination ? { next: r.hints.pagination.linkNext, keys: r.hints.pagination.jsonKeys, rel: r.hints.pagination.htmlRelNext } : null, rl: r.hints?.rateLimit, lic: r.hints?.licenseMention ?? null,
    f: (r.findings ?? []).slice(0, 8).map((f) => `${f.level[0]}:${f.id}`), fields: (r.fields ?? []).slice(0, 30), s: (r.samples ?? []).slice(0, 3).map((x) => ({ id: x.external_id?.slice(0, 40), t: x.title?.slice(0, 60), u: x.canonical_url?.slice(0, 80), p: x.published_at })) };
  const size = () => JSON.stringify(o).length;
  const cut = [() => { o.s = o.s.slice(0, 1); }, () => { o.fields = o.fields.slice(0, 12); }, () => { o.s = []; }, () => { o.rl = undefined; o.pg = o.pg ? { next: o.pg.next ? 'ja' : null, keys: o.pg.keys } : null; }, () => { o.fields = []; }, () => { o.q.drift = undefined; }];
  let n = 0; while (size() > max && n < cut.length) { cut[n++](); if (n) o.truncated = true; }
  return o;
}
