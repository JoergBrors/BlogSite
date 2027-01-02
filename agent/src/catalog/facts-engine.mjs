// Faktenextraktion (ADR-CATALOG-031, M7): wendet die Faktenschemas eines Catalogs (Daten, kein Code) mit den festen Adaptern html.table/pdf.table auf abgerufene
// Dokumente an. Reine Funktionen, kein Netz. Der Server prüft Schema und Schlüssel erneut; hier wird nur normalisiert und vorvalidiert.
import { createHash } from 'node:crypto';
import { extractTable, VERSION as TABLE_V } from './adapters/html-table.mjs';
import { parsePdf, pdfTable, VERSION as PDF_V } from './adapters/pdf.mjs';
import { coerce, fieldError } from './adapters/html-table.mjs';

export const FACT_ENGINE_V = '1';
export const MAX_FACTS_PER_DOC = 500;
export const adapterVersionOfKind = (kind) => (kind === 'html.table' ? TABLE_V : PDF_V);

/** Schemas, die für Adresse und Quelle zuständig sind (urlMatch als Ausdruck, sourceIds als Liste; beides optional, mindestens eines muss passen, wenn angegeben). */
export function schemasFor(def, url, sourceId = null) {
  return (def?.factSchemas ?? []).filter((s) => {
    const e = s.extract; if (!e) return false;
    if (e.urlMatch) { try { if (!new RegExp(e.urlMatch).test(url)) return false; } catch { return false; } }
    if (e.sourceIds?.length && !e.sourceIds.includes(sourceId)) return false;
    return true;
  });
}

const canon = (o) => JSON.stringify(o, (k, v) => (v && typeof v === 'object' && !Array.isArray(v) ? Object.fromEntries(Object.entries(v).sort(([a], [b]) => (a < b ? -1 : 1))) : v));
export const factHash = (normalized) => createHash('sha256').update(canon(normalized)).digest('hex');
export const naturalKeyOf = (schema, n) => schema.naturalKey.map((k) => String(n[k] ?? '').trim().toLowerCase()).join('|');

const fieldOf = (schema, name) => schema.fields.find((f) => f.name === name);
const specOf = (schema) => ({ select: schema.extract.select ?? {}, locale: schema.extract.locale ?? 'auto', ...(schema.extract.skipRowIf ? { skipRowIf: schema.extract.skipRowIf } : {}),
  columns: schema.extract.columns.map((c) => { const f = fieldOf(schema, c.name) ?? {}; return { name: c.name, from: c.from ?? [], loose: c.loose, type: f.type, required: f.required === true, values: f.values, normalize: f.normalize, ...(c.position != null ? { position: c.position } : {}), ...(c.join ? { join: c.join } : {}), ...(c.separator != null ? { separator: c.separator } : {}), ...(c.transform ? { transform: c.transform } : {}) }; }) });

/** Zeilen → Fakten: Konstanten ergänzen, Pflichtfelder und Schlüsselfelder prüfen; fehlerhafte Zeilen werden einzeln mit Grund verworfen. */
function toFacts(schema, rows, ctx) {
  const facts = []; const rejected = []; const consts = schema.extract.constants ?? {};
  for (const r of rows) {
    const n = {}; for (const f of schema.fields) n[f.name] = r.values[f.name] ?? consts[f.name] ?? null;
    const miss = schema.fields.filter((f) => f.required && (n[f.name] === null || n[f.name] === undefined || n[f.name] === '')).map((f) => f.name);
    if (miss.length) { rejected.push({ row: r.provenance.row, reason: miss.map((m) => `missing:${m}`), fields: miss.map((m) => fieldError(m, 'missing', schema.fields.find((f) => f.name === m), n[m])) }); continue; }
    facts.push({ type: schema.type, schemaVersion: schema.schemaVersion, naturalKey: naturalKeyOf(schema, n), normalized: n, hash: factHash(n), provenance: { url: ctx.url, ...r.provenance }, source: ctx.source ?? '' });
  }
  return { facts, rejected };
}

/** Mehrfache Schlüssel innerhalb eines Laufs: gleicher Inhalt ⇒ Duplikat (verworfen), abweichender Inhalt ⇒ Konflikt (beide bleiben erkennbar, nur der erste wird übertragen). */
export function dedupe(facts) {
  const seen = new Map(); const out = []; const conflicts = []; let duplicates = 0;
  for (const f of facts) { const k = `${f.type}|${f.naturalKey}`; const p = seen.get(k); if (!p) { seen.set(k, f); out.push(f); } else if (p.hash === f.hash) duplicates++; else conflicts.push({ type: f.type, key: f.naturalKey }); }
  return { facts: out, conflicts, duplicates };
}

/** Fakten eines Dokuments. @param {{url:string, source?:string, html?:string, pdf?:Buffer}} doc @returns {{schemas:number, tables:number, facts:object[], rejected:object[], conflicts:object[], duplicates:number, status:string, byType:Record<string,number>, issues:string[]}} */
export function extractFacts(def, doc) {
  const list = schemasFor(def, doc.url, doc.source ?? null); const all = []; const rejected = []; const issues = []; let tables = 0; const byType = {}; let status = list.length ? 'ok' : 'no_schema';
  for (const s of list) {
    let rows = []; let st = 'ok';
    if (s.extract.kind === 'html.table') {
      if (doc.html == null) { issues.push(`${s.type}:no_html`); continue; }
      const r = extractTable(doc.html, specOf(s)); st = r.status; tables += r.status === 'no_table' ? 0 : 1; rows = r.rows; for (const x of r.rejected) rejected.push({ type: s.type, row: x.row, reason: x.reason, fields: x.fields }); for (const i of r.issues) issues.push(`${s.type}:${i}`);
    } else if (s.extract.kind === 'pdf.table') {
      if (!doc.pdf) { issues.push(`${s.type}:no_pdf`); continue; }
      const p = parsePdf(doc.pdf); if (p.status !== 'ok' && p.status !== 'partial') { st = p.status; issues.push(`${s.type}:pdf_${p.status}`); }
      else if (p.pages[(s.extract.page ?? 1) - 1]?.quality?.status === 'unreliable') { st = 'text_unreliable'; issues.push(`${s.type}:pdf_page_unreliable`); } // unzuverlässig dekodierter Text ist nie Faktenquelle
      else { const pg = p.pages[(s.extract.page ?? 1) - 1]; const t = pg ? pdfTable(pg, { headerStart: s.extract.headerStart ?? null }) : { status: 'no_table', header: [], rows: [] }; st = t.status; tables += t.status === 'no_table' ? 0 : 1;
        const idx = Object.fromEntries(s.extract.columns.map((c) => [c.name, t.header.findIndex((h) => [c.name, ...(c.from ?? [])].some((a) => a.toLowerCase() === h.toLowerCase()))]));
        const sp = specOf(s); t.rows.forEach((raw, i) => { const values = {}; const errs = []; for (const col of sp.columns) { const k = idx[col.name]; if (k < 0) { if (col.required) errs.push(`${col.name}:missing_column`); continue; } const c = coerce(raw[k], col, sp.locale); if (c.error) errs.push(`${col.name}:${c.error}`); else if (c.empty) { if (col.required) errs.push(`${col.name}:missing`); } else values[col.name] = c.value; }
          if (errs.length) rejected.push({ type: s.type, row: i + 1, reason: errs }); else rows.push({ values, provenance: { table: 0, row: i + 1, page: s.extract.page ?? 1 } }); }); }
    }
    if (st === 'no_table' || st === 'no_columns') { status = 'no_table'; issues.push(`${s.type}:${st}`); }
    const f = toFacts(s, rows, { url: doc.url, source: doc.source }); for (const x of f.rejected) rejected.push({ type: s.type, ...x }); all.push(...f.facts);
  }
  const d = dedupe(all.slice(0, MAX_FACTS_PER_DOC * 2)); for (const f of d.facts) byType[f.type] = (byType[f.type] ?? 0) + 1;
  if (status === 'ok' && rejected.length) status = 'partial'; if (status === 'ok' && !d.facts.length && list.length) status = 'empty';
  return { schemas: list.length, matchedTypes: list.map((s) => s.type), tables, facts: d.facts.slice(0, MAX_FACTS_PER_DOC), rejected: rejected.slice(0, 200), conflicts: d.conflicts, duplicates: d.duplicates, status, byType, issues: issues.slice(0, 20) };
}

/** Upload-Form je Fakt (Server bildet den Schlüssel selbst und ignoriert `naturalKey`/`hash` des Agents). */
export const uploadShape = (f) => ({ type: f.type, schemaVersion: f.schemaVersion, normalized: f.normalized, provenance: f.provenance });
