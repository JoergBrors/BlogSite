// Kostenmatrix (agent/pricing/cost-matrix.json): öffentliche Listenpreise der KI-Anbieter zur Transparenz.
// Reines Nachschlagen: Das Modul ist nirgends in die Kostenerfassung eingehängt; gemessene Kosten kommen weiter aus den konfigurierten
// Preisen (PRICE_<ANBIETER>_*), unbekannte Kosten bleiben unbekannt (ADR-AI-004). Schätzungen sind immer als Schätzung gekennzeichnet.
// Verteilung (ADR-AI-007): Die mit dem Paket gelieferte Datei ist der Anfangsstand. Die Zentrale kann eine neuere Matrix ausliefern; der Agent
// prüft sie (Prüfsumme + Struktur) und legt sie als Überlagerung im Datenverzeichnis ab. Es gilt der Stand mit dem späteren retrievedAt
// (bei Gleichstand der Zentralstand). Fehlerhafte oder manipulierte Dateien werden ignoriert, der gelieferte Stand bleibt erhalten.
import { readFileSync, writeFileSync, renameSync, mkdirSync, existsSync, rmSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const FILE = fileURLToPath(new URL('../pricing/cost-matrix.json', import.meta.url));
const MAX_BYTES = 1_048_576;
const CONF = new Set(['page', 'summary', 'api', 'manual']);
const PRICE_KEYS = new Set(['input', 'output', 'cachedInput', 'cacheWrite5m', 'cacheWrite1h', 'cacheRead', 'storagePerMTokPerHour', 'usd']);
let cached = null;
let dir = null; // <Datenverzeichnis>/pricing
let overlay; // undefined = noch nicht gelesen, null = keine gültige Überlagerung

export function setPricingDir(d) { dir = d ? join(d, 'pricing') : null; overlay = undefined; }
const sha = (t) => createHash('sha256').update(t).digest('hex');
const overlayFile = () => (dir ? join(dir, 'cost-matrix.json') : null);

function numbers(v, path, out) {
  if (v === null || typeof v !== 'object') { if (path) out.push([path, v]); return; }
  for (const [k, x] of Object.entries(v)) {
    const p = path ? `${path}.${k}` : k;
    if (x !== null && typeof x === 'object') numbers(x, p, out);
    else if (typeof x === 'number' || PRICE_KEYS.has(k)) out.push([p, x]);
  }
}

/** Gleiche Regeln wie die Zentrale (src/Pricing/CostMatrix.php). @returns {{ok:boolean, errors:string[], doc:object|null, models:number}} */
export function validateMatrix(text) {
  const e = [];
  if (typeof text !== 'string' || text.trim() === '') return { ok: false, errors: ['leer'], doc: null, models: 0 };
  if (Buffer.byteLength(text) > MAX_BYTES) return { ok: false, errors: ['zu groß'], doc: null, models: 0 };
  let d; try { d = JSON.parse(text); } catch { return { ok: false, errors: ['kein JSON'], doc: null, models: 0 }; }
  if (!d || typeof d !== 'object' || Array.isArray(d)) return { ok: false, errors: ['kein Objekt'], doc: null, models: 0 };
  if (d.schemaVersion !== 1) e.push('schemaVersion muss 1 sein');
  if (typeof d.currency !== 'string' || !d.currency) e.push('currency fehlt');
  if (typeof d.retrievedAt !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(d.retrievedAt) || Number.isNaN(Date.parse(d.retrievedAt)) || new Date(d.retrievedAt).toISOString().slice(0, 10) !== d.retrievedAt) e.push('retrievedAt muss ein Datum JJJJ-MM-TT sein');
  const src = new Set();
  const sources = Array.isArray(d.sources) ? d.sources : (d.sources && typeof d.sources === 'object' ? Object.entries(d.sources).map(([id, v]) => ({ id, ...v })) : []);
  if (!sources.length) e.push('sources fehlt');
  for (const s of sources) { src.add(String(s.id)); if (typeof s.url !== 'string' || !/^https:\/\//.test(s.url)) e.push(`Quelle ${s.id}: https-URL nötig`); }
  let models = 0;
  if (!d.providers || typeof d.providers !== 'object' || Array.isArray(d.providers) || !Object.keys(d.providers).length) e.push('providers fehlt');
  else for (const [pk, pv] of Object.entries(d.providers)) {
    if (!Array.isArray(pv?.models)) { e.push(`providers.${pk}.models fehlt`); continue; }
    const ids = new Set();
    pv.models.forEach((m, i) => {
      const at = `providers.${pk}.models[${i}]`;
      if (!m || typeof m !== 'object' || typeof m.id !== 'string' || !m.id) { e.push(`${at}: id fehlt`); return; }
      const k = m.id.toLowerCase(); if (ids.has(k)) e.push(`${at}: id doppelt`); ids.add(k);
      if (!src.has(String(m.source))) e.push(`${at}: source verweist auf keine vorhandene Quelle`);
      if (!CONF.has(m.confidence)) e.push(`${at}: confidence ungültig`);
      if (m.prices === undefined && m.priceText === undefined) e.push(`${at}: prices oder priceText nötig`);
      const nums = []; numbers(m.prices ?? {}, '', nums);
      for (const [path, v] of nums) { const max = path.endsWith('Tokens') ? 1e8 : 1e5; if (typeof v !== 'number' || !Number.isFinite(v) || v < 0 || v > max) e.push(`${at}.prices.${path}: Zahl 0–${max} nötig`); }
      models++;
    });
  }
  if (!models && !e.length) e.push('keine Modelle');
  return { ok: e.length === 0, errors: e.slice(0, 30), doc: e.length ? null : d, models };
}

function readOverlay() {
  if (overlay !== undefined) return overlay;
  overlay = null;
  const f = overlayFile();
  if (f && existsSync(f)) {
    try {
      const text = readFileSync(f, 'utf8'); const v = validateMatrix(text);
      if (v.ok) overlay = { doc: v.doc, checksum: sha(text.trim()) };
    } catch { overlay = null; }
  }
  return overlay;
}

/** Prüfsumme der Überlagerung (leer = es gilt die mitgelieferte Datei). */
export const overlayChecksum = () => readOverlay()?.checksum ?? '';

export function loadMatrix(file = FILE) {
  if (file !== FILE) return JSON.parse(readFileSync(file, 'utf8'));
  cached ??= JSON.parse(readFileSync(FILE, 'utf8'));
  const o = readOverlay();
  return o && String(o.doc.retrievedAt) >= String(cached.retrievedAt) ? o.doc : cached;
}

/** @returns {{source:'bundled'|'central', retrievedAt:string, checksum:string}} welcher Stand gerade gilt */
export function matrixInfo() {
  const m = loadMatrix(); const o = readOverlay();
  const central = !!o && m === o.doc;
  return { source: central ? 'central' : 'bundled', retrievedAt: m.retrievedAt, checksum: central ? o.checksum : '' };
}

/**
 * Holt bei der Zentrale die eingespielte Matrix, falls sie sich vom Stand des Agents unterscheidet. Gibt immer ein Ergebnis zurück, wirft nie.
 * @param {(path:string, body:object)=>Promise<{status:number, body:any}>} api
 * @returns {Promise<{code:'unchanged'|'updated'|'none'|'rejected'|'error', checksum?:string}>}
 */
export async function syncPricing(api) {
  let r;
  try { r = await api('/api/connect/agent/catalogs', { op: 'pricing', have: overlayChecksum() }); } catch { return { code: 'error' }; }
  if (r?.status !== 200) return { code: 'error' };
  const p = r.body?.pricing;
  if (!p) return { code: 'none' }; // in der Zentrale ist nichts eingespielt
  if (p.unchanged === true) return { code: 'unchanged', checksum: String(p.checksum ?? '') };
  const text = typeof p.json === 'string' ? p.json : '';
  if (!dir || !/^[0-9a-f]{64}$/.test(String(p.checksum)) || sha(text) !== p.checksum || !validateMatrix(text).ok) return { code: 'rejected' };
  try {
    mkdirSync(dir, { recursive: true });
    const tmp = join(dir, `cost-matrix.${process.pid}.tmp`);
    writeFileSync(tmp, text, { mode: 0o600 });
    renameSync(tmp, overlayFile());
  } catch { return { code: 'error' }; }
  overlay = undefined;
  return { code: 'updated', checksum: p.checksum };
}

/** Entfernt die Überlagerung (zurück zur mitgelieferten Datei). */
export function resetOverlay() { const f = overlayFile(); if (f && existsSync(f)) rmSync(f); overlay = undefined; }

/** @returns {object|null} Modelleintrag (Anbieter + Modell-ID, ohne Beachtung der Groß-/Kleinschreibung) oder null. */
export function findModel(provider, id, matrix = loadMatrix()) {
  const list = matrix.providers?.[provider]?.models;
  if (!Array.isArray(list)) return null;
  const k = String(id ?? '').toLowerCase();
  return list.find((m) => m.id.toLowerCase() === k || (m.apiId && m.apiId.toLowerCase() === k)) ?? null;
}

const TIERS = new Set(['standard', 'batch', 'flex', 'fast', 'ultrafast', 'standardDataZone']);

/**
 * Schätzt die Kosten einer Anfrage nach Listenpreis (USD). Gibt null zurück, wenn Anbieter, Modell, Stufe oder Preise unbekannt sind
 * (nie 0 raten). Nur Text-Token; Werkzeuge (Websuche) sind nicht enthalten, siehe providers.<anbieter>.tools.
 * @param {{provider:string, model:string, inputTokens:number, outputTokens:number, cachedInputTokens?:number, tier?:string}} q
 * @returns {{usd:number, estimated:true, tier:string, longContext:boolean, source:string, confidence:string, retrievedAt:string}|null}
 */
export function estimateCostUsd(q, matrix = loadMatrix()) {
  const tier = q.tier ?? 'standard';
  const m = TIERS.has(tier) ? findModel(q.provider, q.model, matrix) : null;
  const inTok = Number(q.inputTokens), outTok = Number(q.outputTokens), cached = Number(q.cachedInputTokens ?? 0);
  if (!m || !m.prices || ![inTok, outTok, cached].every((n) => Number.isFinite(n) && n >= 0) || cached > inTok) return null;
  const lc = m.prices.longContext; const useLong = !!lc && inTok > lc.thresholdInputTokens && !!lc[tier === 'standard' || tier === 'batch' ? tier : 'standard'];
  const row = useLong ? lc[tier === 'batch' ? 'batch' : 'standard'] : m.prices[tier];
  if (!row || !Number.isFinite(row.input) || !Number.isFinite(row.output)) return null;
  if (cached > 0 && !Number.isFinite(row.cachedInput ?? row.cacheRead)) return null; // Cache-Preis unbekannt: keine Schätzung
  const cachedRate = row.cachedInput ?? row.cacheRead ?? 0;
  const usd = ((inTok - cached) * row.input + cached * cachedRate + outTok * row.output) / 1e6;
  return { usd, estimated: true, tier, longContext: useLong, source: m.source, confidence: m.confidence, retrievedAt: matrix.retrievedAt };
}
