// Deep Link Fetcher (ADR-CATALOG-015): ruft eine Referenz nur gemäß Link-Richtlinie des Catalogs ab (Hosts/Pfade/Typen/Größe). Jede Weiterleitung wird erneut gegen die Hostliste geprüft (safeFetch).
import { createHash } from 'node:crypto';
import { governedFetch } from '../gateway/fetch-governor.mjs';
import { htmlToDoc, textToDoc, jsonToDoc, contentKind } from './extract.mjs';
import { extractFacts } from './facts.mjs';
import { classifyPage } from './enrich/extractors.mjs';
import { parsePdf, VERSION as PDF_V } from './adapters/pdf.mjs';
import { parseTables, VERSION as TABLE_V } from './adapters/html-table.mjs';

const TRACKING = /^(utm_[a-z]+|fbclid|gclid|mc_eid|mc_cid|ref_src)$/i;
/** Einheitliche Normalisierung für Link-Kandidaten: nur https ohne Zugangsdaten, ohne Fragment und Tracking-Parameter. Gleiche Regel im Worker, im Dry-Run und vor dem Abruf (sonst gelten Duplikate als verschiedene Dokumente). @returns {string|null} */
export function normalizeLink(raw, base) {
  let u; try { u = new URL(String(raw).trim(), base); } catch { return null; } // relative Adressen nur mit Basis (ADR-CATALOG-031)
  if (u.protocol !== 'https:' || u.username || u.password || !u.hostname) return null;
  u.hash = ''; for (const k of [...u.searchParams.keys()]) if (TRACKING.test(k)) u.searchParams.delete(k);
  u.hostname = u.hostname.replace(/\.$/, '').toLowerCase();
  return u.href;
}

/** Hash der Link-Richtlinie (Hosts, Pfade, Typen, Grenzen): Änderungen machen gespeicherte Abrufergebnisse ungültig (Cache-Invalidierung). */
export function linkPolicyHash(p) {
  const s = (a) => [...(a ?? [])].map(String).sort();
  const base = { e: p?.enabled === true, h: s(p?.hosts), p: s(p?.paths), t: s(p?.types ?? ['html', 'json', 'text']), l: p?.maxLinks ?? 2, b: p?.maxBytes ?? 1_000_000 };
  const ext = {}; // neue Felder nur wenn gesetzt: alte Richtlinien behalten ihren Hash (keine Invalidierung)
  if (p?.exactPaths?.length) ext.x = s(p.exactPaths); if (p?.exclude?.length) ext.n = s(p.exclude); if (p?.excludePatterns?.length) ext.xp = s(p.excludePatterns); if (p?.prefer?.length) ext.pf = p.prefer.map((x) => `${x.match}:${x.weight}`).sort(); if (p?.classify) ext.cl = JSON.stringify(p.classify); for (const [k, f] of [['maxDepth', 'd'], ['maxRequests', 'r'], ['maxTotalBytes', 'tb'], ['maxRunSeconds', 's']]) if (p?.[k] != null) ext[f] = p[k];
  return createHash('sha256').update(JSON.stringify({ ...base, ...ext })).digest('hex').slice(0, 12);
}

/** Prüfung einer Adresse gegen die Richtlinie – dieselbe Regel wie serverseitig (Host exakt, Pfad als Präfix; leere Pfadliste = alle Pfade). @returns {string|null} Fehlercode oder null */
/** Dateiendungen, die nie als Dokument abgerufen werden (Bilder, Medien, Archive, Skripte, Office): Ausschluss VOR dem HTTP-Abruf (Spiegel: LinkPolicy::MEDIA_EXTENSIONS). PDF nur, wenn die Richtlinie den Typ pdf erlaubt. */
export const MEDIA_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico', 'bmp', 'tif', 'tiff', 'avif', 'heic', 'mp3', 'wav', 'ogg', 'mp4', 'webm', 'mov', 'avi', 'mkv', 'zip', 'gz', 'tar', '7z', 'rar', 'exe', 'msi', 'dmg', 'css', 'js', 'map', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'];
export function policyCheck(policy, url) {
  let u; try { u = new URL(url); } catch { return 'invalid'; }
  if (u.protocol !== 'https:' || u.username || u.password) return 'invalid';
  if (!(policy?.enabled && (policy.hosts ?? []).includes(u.hostname.toLowerCase()))) return 'host_not_allowed';
  const path = u.pathname; const ext = /\.([a-z0-9]{1,5})$/i.exec(path)?.[1]?.toLowerCase(); if (ext && MEDIA_EXTENSIONS.includes(ext)) return 'media_excluded'; if (ext === 'pdf' && !(policy.types ?? []).includes('pdf')) return 'type_not_allowed';
  if ((policy.exclude ?? []).some((x) => path.startsWith(x))) return 'excluded'; // Ausschlüsse gewinnen immer
  const low = path.toLowerCase(); if ((policy.excludePatterns ?? []).some((x) => low.includes(x))) return 'excluded_pattern';
  const pre = policy.paths ?? []; const exact = policy.exactPaths ?? []; const trim = (x) => x.replace(/\/+$/, '');
  if ((pre.length || exact.length) && !exact.some((e) => trim(path) === trim(e)) && !pre.some((p) => path.startsWith(p))) return 'path_not_allowed';
  return null;
}

/**
 * Link-Kandidaten eines Datensatzes wählen: zuerst normalisieren und gegen die Richtlinie prüfen, erst danach auf maxLinks begrenzen
 * (sonst verbrauchen Seitenrahmen-Links fremder Hosts die Grenze und es bleibt kein zulässiger Link übrig).
 * @param {object} policy @param {string[]} urls in Prioritätsreihenfolge (canonical_url, Belege, Anreicherungs-Referenzen) @param {{excludeUrl?:string}} [o]
 * @returns {{eligible:string[], skipped:Record<string,number>, candidates:number}}
 */
export function selectLinks(policy, urls, o = {}) {
  const skipped = {}; const seen = new Set(); const eligible = []; const bump = (k) => { skipped[k] = (skipped[k] ?? 0) + 1; }; let candidates = 0;
  const pref = (policy?.prefer ?? []); const boost = (url, text) => { let s = 0; const hay = `${(() => { try { return new URL(url, o.base).pathname; } catch { return String(url); } })()} ${text ?? ''}`.toLowerCase(); for (const p of pref) if (hay.includes(p.match)) s += p.weight; return s; }; // Priorisierung nach Textbausteinen in Pfad und Linktext
  const list = (urls ?? []).map((x, i) => (typeof x === 'string' ? { url: x, score: boost(x, ''), i } : x && typeof x.url === 'string' ? { url: x.url, score: (Number(x.score) || 0) + boost(x.url, x.text), i, text: x.text } : null)).filter(Boolean).sort((a, b) => b.score - a.score || a.i - b.i); // Relevanz zuerst, sonst Eingangsreihenfolge
  const xp = policy?.excludePatterns ?? [];
  for (const { url: raw, text } of list) {
    candidates++;
    if (text && xp.some((x) => String(text).toLowerCase().includes(x))) { bump('excluded_pattern'); continue; } // andere Klasse laut Linktext
    const n = normalizeLink(raw, o.base); if (!n) { bump('invalid'); continue; }
    if (seen.has(n)) { bump('duplicate'); continue; } seen.add(n);
    const c = policyCheck(policy, n); if (c) { bump(c); continue; } // ausgeschlossene Klassen/Pfade zählen nie auf das Budget (maxLinks)
    if (eligible.length >= (policy.maxLinks ?? 2)) { bump('limit'); continue; }
    eligible.push(n);
  }
  return { eligible, skipped, candidates };
}

/**
 * Dokumentklassifikation aus der Link-Richtlinie (`classify`): Dokumenttyp und Klasse über Textbausteine in Pfad/Titel, Saison als erste Jahreszahl 19xx/20xx in Pfad, sonst Titel.
 * Unbekanntes bleibt weggelassen (nie geraten). @returns {{docType?:string, docClass?:string, season?:number}}
 */
export const docCtx = (doc) => ({ heading: doc?.sections?.[0]?.h ?? '', caption: (doc?.tables ?? []).map((t) => t.heading ?? t.caption ?? '').join(' '), text: (doc?.sections ?? []).map((x) => `${x.h ?? ''} ${x.t ?? ''}`).join(' ').slice(0, 4000) });
export const CLASSIFY_FIELDS = Object.freeze(['docType', 'class', 'season']);
const KEY_OF = { docType: 'docType', class: 'docClass', season: 'season' };
const YEAR_RE = /(?:^|[^0-9])((?:19|20)\d{2})(?![0-9])/g;
/** Zweistellige Jahre in Datumsangaben (tt.mm.jj): nur mit ausdrücklicher Konfiguration, Jahrhundert fest, zulässiger Bereich begrenzt; außerhalb ⇒ verworfen und ausgewiesen. */
export function shortYearDates(text, cfg) {
  const out = []; const rejected = []; if (!cfg) return { years: out, rejected };
  for (const m of String(text).matchAll(/(?:^|[^0-9.])(\d{1,2})\.(\d{1,2})\.(\d{2})(?![0-9])/g)) {
    const d = +m[1]; const mo = +m[2]; const yy = +m[3]; if (d < 1 || d > 31 || mo < 1 || mo > 12) continue; const index = m.index + m[0].indexOf(m[1]);
    if (yy >= cfg.min && yy <= cfg.max) out.push({ year: cfg.century + yy, raw: m[0].trim(), index }); else rejected.push({ raw: m[0].trim(), reason: 'short_year_out_of_range' });
  }
  return { years: out, rejected };
}
const snip = (t, i, n = 0) => String(t).slice(Math.max(0, i - 24), i + 36 + n).replace(/\s+/g, ' ').trim();
/** Kontext einer Jahreszahl im Fließtext: historical | publication | validity | season (Schlüsselwörter im Fenster davor, aus `classify.textContext`). */
export const yearContext = (text, idx, cfg) => {
  const t = String(text); let start = idx; const lst = /(?:(?:19|20)\d{2}\s*(?:,|;|\/|–|-|und|bis)\s*)+$/i.exec(t.slice(Math.max(0, idx - 200), idx)); if (lst) start = idx - lst[0].length; // Jahreslisten erben den Kontext ihres Listenkopfs
  let before = t.slice(Math.max(0, start - (cfg?.window ?? 30)), start).toLowerCase(); const cut = Math.max(before.lastIndexOf('. '), before.lastIndexOf('! '), before.lastIndexOf('? '), before.lastIndexOf('; '), before.lastIndexOf('\n')); if (cut >= 0) before = before.slice(cut + 2); // nur der eigene Satz zählt
  for (const k of ['historical', 'publication', 'validity']) if ((cfg?.[k] ?? []).some((kw) => before.includes(kw))) return k; return 'season';
};
const ladderOf = (list, dflt) => (list?.length ? list : dflt).map((g) => (Array.isArray(g) ? g : [g]));
/**
 * Klassifizierung mit Rangfolge und vollständiger Evidence (ADR-CATALOG-032). Je Feld werden ALLE Kandidaten (Wert, Quelle, Rang, Kontext) erfasst, dann entscheidet die Rangfolge:
 *  Rang −2 urlRules (exakte/Präfix-Pfadregeln) · −1 seasonPattern (nur Adresse) · danach die Gruppen aus `from` (Typ/Klasse) bzw. `seasonFrom` (Saison; verschachtelte Listen = gleicher Rang).
 * Die erste Gruppe mit Treffer entscheidet; niedrigere Gruppen bestätigen oder werden mit Begründung verworfen (`overruled`), sie überstimmen nie. Konflikt nur, wenn GLEICHRANGIGE Kandidaten verschiedene Werte liefern
 * (Typ: vorher `docTypePriority`, Klasse: `multiClass`). Jahre im Text zählen nach Kontext: historisch, Veröffentlichung, Gültigkeit und Upload-Ordner sind nie Saison.
 * @returns {{docType?:string, docClass?:string, season?:number, seasonAmbiguous?:number[], cls:{fields:object, candidates:object, conflicts:object[], ignored:object[]}}}
 */
export function classifyDetail(policy, url, title = '', ctx = {}) {
  const c = policy?.classify; const cls = { fields: {}, candidates: { docType: [], class: [], season: [] }, conflicts: [], ignored: [] }; if (!c) return { cls };
  let path = ''; try { path = new URL(url).pathname; } catch { /* ohne Pfad */ }
  const parts = { url: path, title, heading: ctx.heading ?? '', caption: ctx.caption ?? '', text: ctx.text ?? '' }; const from = ladderOf(c.from, [['url'], ['title']]); const out = {};
  const upload = /\/uploads\/(\d{4})\/\d{2}\//i.exec(path); if (upload) { cls.ignored.push({ field: 'season', value: Number(upload[1]), reason: 'upload_folder' }); cls.candidates.season.push({ value: Number(upload[1]), source: 'url', rank: null, context: 'upload', status: 'ignored', reason: 'Upload-Datum ist keine Saison' }); }
  const norm = (p) => p.replace(/\/+$/, '') || '/'; const rules = (c.urlRules ?? []).filter((r) => (r.match === 'exact' ? norm(path) === norm(r.path) : path.startsWith(r.path)));
  const rule = rules.sort((x, y) => (x.match === 'exact' ? 0 : 1) - (y.match === 'exact' ? 0 : 1) || y.path.length - x.path.length)[0];
  const add = (f, cand) => { if (cls.candidates[f].length < 16) cls.candidates[f].push(cand); };
  const settle = (f, cands, { priority, multi } = {}) => { // cands: aktive Kandidaten {value, source, rank, ...}; legt Status fest und gibt den Wert oder null zurück
    const act = cands.filter((x) => x.status === 'active'); if (!act.length) return null; const top = Math.min(...act.map((x) => x.rank)); const grp = act.filter((x) => x.rank === top); const vals = [...new Set(grp.map((x) => x.value))]; let val = null; let via;
    if (vals.length === 1) val = vals[0];
    else if (priority) { const listed = vals.filter((v) => priority.includes(v)).sort((x, y) => priority.indexOf(x) - priority.indexOf(y)); if (listed.length) { val = listed[0]; via = 'docTypePriority'; } }
    if (val === null && vals.length > 1 && multi) { val = multi; via = 'multiClass'; }
    for (const x of act) { if (x.rank !== top) x.status = x.value === val || (val === multi && multi) ? 'confirmed' : 'overruled'; else if (val === null) x.status = 'conflict'; else x.status = via ? (x.value === val ? 'selected' : 'overruled') : 'selected'; if (x.status === 'overruled') x.reason = x.rank !== top ? `niedrigerer Rang als ${grp[0].source}` : `docTypePriority: ${val} vor ${x.value}`; }
    if (val === null) { cls.conflicts.push({ field: f, kind: 'equal_rank', rank: top, values: [...vals].sort().map((v) => ({ value: v, sources: [...new Set(grp.filter((x) => x.value === v).map((x) => x.source))] })) }); return null; }
    cls.fields[f] = { value: val, source: grp.find((x) => x.value === val || via === 'multiClass')?.source ?? grp[0].source, rank: top, ...(via ? { via } : {}) }; return val;
  };
  for (const f of ['docType', 'class']) {
    if (!c[f] && !(rule && rule[f] != null)) continue; const cands = [];
    if (rule && rule[f] != null) cands.push({ value: rule[f], source: 'urlRule', rank: -2, match: `${rule.match}:${rule.path}`, status: 'active' });
    from.forEach((grp, gi) => { for (const src of grp) { const hay = String(parts[src] ?? '').toLowerCase(); for (const [m, v] of Object.entries(c[f] ?? {})) if (hay.includes(m)) cands.push({ value: v, source: src, rank: gi, match: m, status: 'active' }); } });
    const v = settle(f, cands, f === 'docType' ? { priority: c.docTypePriority } : { multi: c.multiClass }); cands.forEach((x) => add(f, x)); if (v !== null) out[KEY_OF[f]] = v;
  }
  if (c.season || (rule && rule.season != null)) {
    const cands = []; const sfrom = ladderOf(c.seasonFrom ?? c.from, [['url'], ['title']]);
    if (rule && rule.season != null) cands.push({ value: rule.season, source: 'urlRule', rank: -2, context: 'explicit', status: 'active' });
    if (c.season) {
      if (c.seasonPattern) { try { const m = new RegExp(c.seasonPattern, 'i').exec(path); if (m?.[1]) cands.push({ value: Number(m[1]), source: 'seasonPattern', rank: -1, context: 'explicit', excerpt: snip(path, m.index), status: 'active' }); } catch { /* ungültig: ignoriert */ } }
      sfrom.forEach((grp, gi) => { for (const src of grp) {
        if (src === 'parent') continue; // wird nach dem Lauf über inheritClassification eingeordnet
        const t = src === 'url' ? path.replace(/\/uploads\/\d{4}\/\d{2}\//gi, '/') : String(src === 'textPattern' ? parts.text : parts[src] ?? '');
        if (src === 'textPattern') { if (c.seasonTextPattern) { try { const m = new RegExp(c.seasonTextPattern, 'i').exec(t); if (m?.[1]) { const y = m[1].length === 2 ? (c.shortYears && +m[1] >= c.shortYears.min && +m[1] <= c.shortYears.max ? c.shortYears.century + +m[1] : null) : Number(m[1]); const ix = m.index + m[0].lastIndexOf(m[1]); const cx = yearContext(t, ix, c.textContext); if (y) cands.push({ value: y, source: 'textPattern', rank: gi, context: cx === 'season' ? 'targeted' : cx, excerpt: snip(t, ix), status: cx === 'season' ? 'active' : 'ignored', ...(cx === 'season' ? {} : { reason: `Jahr im Kontext „${cx}“ (keine Saison)` }) }); } } catch { /* ungültig */ } } return; }
        for (const m of t.matchAll(YEAR_RE)) { const idx = m.index + m[0].indexOf(m[1]); const ctxn = src === 'url' ? 'explicit' : yearContext(t, idx, c.textContext); cands.push({ value: Number(m[1]), source: src, rank: gi, context: ctxn, excerpt: snip(t, idx), status: ctxn === 'explicit' || ctxn === 'season' ? 'active' : 'ignored', ...(ctxn === 'explicit' || ctxn === 'season' ? {} : { reason: `Jahr im Kontext „${ctxn}“ (keine Saison)` }) }); }
        if (src !== 'url') { const sd = shortYearDates(t, c.shortYears); for (const y of sd.years) { const ctxn = yearContext(t, y.index, c.textContext); cands.push({ value: y.year, source: src, rank: gi, context: ctxn, excerpt: snip(t, y.index), status: ctxn === 'season' ? 'active' : 'ignored', ...(ctxn === 'season' ? {} : { reason: `Datum im Kontext „${ctxn}“ (keine Saison)` }) }); } for (const r of sd.rejected) cls.ignored.push({ field: 'season', value: r.raw, reason: r.reason }); }
      } });
    }
    const v = settle('season', cands); cands.forEach((x) => add('season', x)); if (v !== null) out.season = v; else { const ys = [...new Set(cls.conflicts.filter((x) => x.field === 'season').flatMap((x) => x.values.map((y) => y.value)))].sort(); if (ys.length) out.seasonAmbiguous = ys; }
  }
  return { ...out, cls };
}
/** Klassifizierung ohne Diagnose (Server-Upload und Altaufrufer): nur docType, docClass, season (+ seasonAmbiguous). */
export function classifyDoc(policy, url, title = '', ctx = {}) { const { cls, ...o } = classifyDetail(policy, url, title, ctx); return o; }

/** Anforderungen je Dokumenttyp: ohne Eintrag gilt alles Konfigurierte (docType/class/season); mit `requirements[docType]` nur `require`, der Rest ist mit Begründung „nicht anwendbar“. */
export function classifyRequirements(policy, docType) {
  const c = policy?.classify ?? {}; const wanted = CLASSIFY_FIELDS.filter((f) => (f === 'season' ? !!c.season : !!c[f]));
  const r = docType ? c.requirements?.[docType] : null; if (!r) return { require: wanted, notApplicable: {}, seasonMode: 'required' };
  const na = { ...(r.notApplicable ?? {}) }; return { require: (r.require ?? wanted).filter((f) => wanted.includes(f) && !na[f]), notApplicable: na, seasonMode: r.seasonMode ?? (na.season ? 'not_applicable' : 'required') };
}
/**
 * Saison/Klasse/Typ aus eindeutig verknüpftem Eltern-Dokument übernehmen (`classify.inherit`): nur wenn das Elterndokument im selben Lauf vorliegt und das Feld dort belegt ist; abweichende eigene Werte bleiben und werden als Konflikt gekennzeichnet.
 * Verändert die Einträge (docs[].cls.fields[f].via='parent') und gibt die Anzahl übernommener Felder zurück.
 */
export function inheritClassification(docs, policy) {
  const inh = (policy?.classify?.inherit ?? []).filter((f) => CLASSIFY_FIELDS.includes(f)); if (!inh.length) return 0; let n = 0;
  const sl = ladderOf(policy.classify.seasonFrom ?? policy.classify.from, [['url'], ['title']]); const pr = sl.findIndex((g) => g.includes('parent')); const parentRank = { season: pr >= 0 ? pr : null, class: null, docType: null };
  const byUrl = new Map(docs.filter((d) => d.code === 'ok' || d.code === undefined).map((d) => [d.url, d]));
  for (const d of docs) {
    const p = d.parentUrl && d.parentUrl !== d.url ? byUrl.get(d.parentUrl) : null; if (!p) continue; const diag = d.cls ?? { fields: {}, candidates: { docType: [], class: [], season: [] }, conflicts: [], ignored: [] }; // ohne cls (Upload-Form) nur Werte, keine Diagnose
    for (const f of inh) {
      const k = KEY_OF[f]; const pv = p[k]; if (pv === undefined || pv === null) continue; const own = diag.fields[f]; const pk = parentRank[f]; const cand = (status, reason) => { if (diag.candidates?.[f] && diag.candidates[f].length < 16) diag.candidates[f].push({ value: pv, source: 'parent', rank: pk, parent: p.url, status, ...(reason ? { reason } : {}) }); };
      const unresolved = diag.conflicts.filter((x) => x.field === f); const blockedAbove = unresolved.some((x) => pk === null || x.rank < pk);
      if ((d[k] === undefined || d[k] === null) && !blockedAbove) { d[k] = pv; diag.fields[f] = { value: pv, source: 'parent', rank: pk, via: 'parent', parent: p.url }; n++; delete d.seasonAmbiguous; diag.conflicts = diag.conflicts.filter((x) => x.field !== f); cand('selected'); }
      else if (d[k] === pv) cand('confirmed');
      else if (d[k] !== undefined && d[k] !== null && pk !== null && own && own.rank > pk) { for (const x of diag.candidates?.[f] ?? []) if (x.status === 'selected') { x.status = 'overruled'; x.reason = 'niedrigerer Rang als parent'; } d[k] = pv; diag.fields[f] = { value: pv, source: 'parent', rank: pk, via: 'parent', parent: p.url }; n++; cand('selected'); }
      else cand('overruled', own ? `niedrigerer Rang als ${own.source}` : 'unaufgelöster Konflikt höheren Rangs');
    }
    if (d.cls) d.cls = diag;
  }
  return n;
}
/** Maschinenlesbare Evidence je Dokument: je Feld ausgewählter Wert, alle Kandidaten (Wert, Quelle, Rang, Kontext, Status, Begründung), Konflikte, ignorierte Angaben, Pflicht/nicht anwendbar mit Begründung. Erfolgreiche Klassifizierungen eingeschlossen. */
export function classificationEvidence(policy, d) {
  const g = classificationGaps(policy, d); const req = classifyRequirements(policy, d.docType); const fields = {};
  for (const f of CLASSIFY_FIELDS) {
    const cands = d.cls?.candidates?.[f] ?? []; const sel = d.cls?.fields?.[f] ?? null; const na = g.notApplicable[f] ?? null; const configured = f === 'season' ? !!policy?.classify?.season : !!policy?.classify?.[f]; if (!configured && !sel && !cands.length) continue;
    fields[f] = { status: sel ? 'selected' : na ? 'not_applicable' : g.conflicts.some((c) => c.field === f) ? 'conflict' : 'missing', required: req.require.includes(f), selected: sel ? { value: sel.value, source: sel.source, rank: sel.rank ?? null, ...(sel.via ? { via: sel.via } : {}), ...(sel.parent ? { parent: sel.parent } : {}) } : null, candidates: cands, ...(na ? { reason: na } : {}) };
  }
  return { url: d.url, status: g.conflicts.length ? 'conflict' : g.missing.length ? 'incomplete' : 'ok', docType: d.docType ?? null, class: d.docClass ?? null, season: d.season ?? null, validity: g.validity, missing: g.missing, notApplicable: g.notApplicable, conflicts: d.cls?.conflicts ?? [], ignored: d.cls?.ignored ?? [], fields };
}
/** Lücken je Dokument: fehlend (Pflicht laut Anforderungen und nicht belegt), nicht anwendbar (mit Begründung), Konflikte. Saisonübergreifende/unbekannte Gültigkeit wird ausdrücklich ausgewiesen, nie als Saison erfunden. */
export function classificationGaps(policy, d) {
  const req = classifyRequirements(policy, d.docType); const missing = req.require.filter((f) => d[KEY_OF[f]] === undefined || d[KEY_OF[f]] === null);
  const conflicts = (d.cls?.conflicts ?? []).filter((x) => req.require.includes(x.field));
  const validity = req.notApplicable.season || req.seasonMode !== 'required' ? (req.seasonMode === 'cross_season' ? 'cross_season' : req.seasonMode === 'unknown_validity' ? 'unknown' : 'not_applicable') : 'season';
  return { url: d.url, docType: d.docType ?? null, missing, notApplicable: req.notApplicable, conflicts, validity, found: Object.fromEntries(Object.entries(d.cls?.fields ?? {}).map(([f, v]) => [f, { value: v.value, source: v.source, ...(v.parent ? { parent: v.parent } : {}) }])), ignored: d.cls?.ignored ?? [] };
}

/** @returns {Promise<{code:string, doc?:{url,title,type,hash,sections,facts}}>} Codes: ok, invalid, host_not_allowed, path_not_allowed, type_not_allowed, blocked, too_large, network, http_<n>, format */
export async function fetchReference(url, policy, { fetchImpl, resolve, observe, gate, purpose } = {}) {
  const bad = policyCheck(policy, url); if (bad) return { code: bad };
  const u = new URL(url); let r;
  try { r = await governedFetch(u.href, { purpose: purpose ?? 'deeplink', allowHosts: policy.hosts, resolve, fetchImpl, ...(observe ? { observe } : {}), ...(gate ? { gate } : {}), timeoutMs: 15000, maxBytes: policy.maxBytes ?? 1_000_000, headers: { accept: `text/html,application/json,text/plain,text/markdown${(policy.types ?? []).includes('pdf') ? ',application/pdf' : ''}` } }); }
  catch (e) { return { code: e?.fixture || /fixture_missing/.test(String(e?.message)) ? 'fixture_missing' : e?.code === 'robots_disallowed' ? 'robots_disallowed' : /Erlaubnisliste|gesperrt|Nur HTTPS|Zugangsdaten/.test(String(e.message)) ? 'blocked' : /zu groß/i.test(String(e.message)) ? 'too_large' : 'network' }; }
  if (r.status >= 400) return { code: `http_${r.status}` };
  const ct = r.headers?.get?.('content-type'); const type = /application\/pdf/i.test(ct ?? '') ? 'pdf' : contentKind(ct); // PDF nur, wenn die Richtlinie den Typ ausdrücklich erlaubt
  if (!type || !(policy.types ?? ['html', 'json', 'text']).includes(type)) return { code: 'type_not_allowed' };
  if (type === 'pdf') { // eigener Minimal-Parser (ADR-CATALOG-031): gescannt/verschlüsselt/zu groß ⇒ eindeutiger Code, nie erfundener Text
    const p = parsePdf(r.body ?? Buffer.alloc(0), { maxBytes: policy.maxBytes ?? 1_000_000 }); const map = { not_extractable: 'not_extractable', encrypted: 'encrypted', too_large: 'too_large', not_pdf: 'format', unsupported: 'pdf_unsupported' };
    if (map[p.status]) return { code: map[p.status], bytes: r.body?.length ?? 0 };
    // Nur verlässlich dekodierte Seiten werden indexiert (nie als LLM-Kontext/Faktenquelle); unzuverlässige Seiten bleiben mit Ursache und Seitenzahl in `quality` ausgewiesen, nichts wird still entfernt
    const sections = p.pages.filter((x) => x.text && x.quality?.status !== 'unreliable').map((x) => ({ h: `Seite ${x.n}`, t: x.text.slice(0, 20_000) })); if (!sections.length && p.quality?.status !== 'unreliable') return { code: 'not_extractable', bytes: r.body?.length ?? 0 };
    const quality = p.quality ? { status: p.quality.status, metrics: p.quality.metrics, causes: p.quality.causes.slice(0, 12), unreliablePages: p.quality.unreliablePages.slice(0, 60) } : undefined;
    return { code: 'ok', doc: { url: u.href, title: p.meta.title || u.pathname.split('/').pop() || u.hostname, type: 'pdf', hash: createHash('sha256').update(r.body).digest('hex'), sections, facts: [], extraction: p.status === 'partial' ? 'partial' : 'ok', adapterVersion: PDF_V, bytes: r.body.length, pages: p.pages.length, ...(quality ? { quality } : {}) }, bytes: r.body.length, rawPdf: r.body };
  }
  const d = type === 'html' ? htmlToDoc(r.text) : type === 'json' ? jsonToDoc(r.text) : textToDoc(r.text, type === 'markdown');
  if (!d || !d.sections.length) return { code: 'format' };
  if (type === 'html') { const cls = classifyPage(r.text, d.sections.map((x) => `${x.h} ${x.t}`).join('\n'), d.title, /"@type"\s*:\s*"(News)?Article"/i.test(r.text)); if (cls) return { code: cls }; } // JS-Hülle, Anmeldung, Challenge, Einwilligung: nie als Dokument ablegen (F-24)
  const facts = extractFacts({ title: d.title, summary: d.sections.slice(0, 8).map((s) => s.t).join('\n').slice(0, 6000), canonical_url: u.href });
  const tables = type === 'html' ? parseTables(r.text, { maxTables: 10 }).map((t) => ({ heading: t.heading, header: t.header, rowCount: t.rows.length, rows: t.rows.slice(0, 20) })) : []; // Tabellenstruktur statt Fließtext (M8)
  const bytes = Buffer.byteLength(r.text);
  return { code: 'ok', doc: { url: u.href, title: d.title, type, hash: createHash('sha256').update(r.text).digest('hex'), sections: d.sections, truncation: d.truncation, facts, extraction: d.truncation?.truncated ? 'partial' : 'ok', adapterVersion: type === 'html' ? TABLE_V : '1', bytes, ...(tables.length ? { tables } : {}) }, bytes, ...(type === 'html' ? { links: extractHtmlLinks(r.text, u.href, { max: 60 }), raw: r.text } : {}) };
}

/**
 * Link-Kandidaten aus einer HTML-Seite (ADR-CATALOG-031): relative Adressen werden gegen `<base href>` bzw. die Seitenadresse aufgelöst; Links in Navigation, Kopf-/Fußbereich und
 * Randspalten zählen weniger als Links im Inhalt; PDF-Adressen und Links mit Text gewinnen. Reine Funktion, kein Netz.
 * @returns {{url:string, text:string, score:number, region:'content'|'chrome'}[]} nach Relevanz sortiert, ohne Duplikate
 */
export function extractHtmlLinks(html, pageUrl, { max = 200 } = {}) {
  const src = String(html ?? '').replace(/<!--[\s\S]*?-->/g, '').replace(/<(script|style)\b[\s\S]*?<\/\1>/gi, ''); let base = pageUrl;
  const b = /<base\b[^>]*\bhref\s*=\s*["']([^"']+)["']/i.exec(src); if (b) { try { base = new URL(b[1], pageUrl).href; } catch { /* Basis ungültig: Seitenadresse */ } }
  const chrome = []; for (const m of src.matchAll(/<(nav|header|footer|aside)\b[\s\S]*?<\/\1>/gi)) chrome.push([m.index, m.index + m[0].length]);
  const out = []; const seen = new Set();
  for (const m of src.matchAll(/<a\b([^>]*)>([\s\S]*?)<\/a>/gi)) {
    const h = /\bhref\s*=\s*("([^"]*)"|'([^']*)')/i.exec(m[1]); if (!h) continue; const n = normalizeLink((h[2] ?? h[3]).replace(/&amp;/g, '&'), base); if (!n || seen.has(n)) continue; seen.add(n);
    const text = m[2].replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 120); const inChrome = chrome.some(([a, z]) => m.index >= a && m.index < z);
    const score = (inChrome ? 0 : 2) + (text.length > 3 ? 1 : 0) + (/\.pdf($|\?)/i.test(n) ? 1 : 0); out.push({ url: n, text, score, region: inChrome ? 'chrome' : 'content' });
  }
  return out.map((x, i) => ({ ...x, i })).sort((a, b) => b.score - a.score || a.i - b.i).slice(0, max).map(({ i, ...x }) => x);
}
