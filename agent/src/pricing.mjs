// Kostenmatrix (agent/pricing/cost-matrix.json): öffentliche Listenpreise der KI-Anbieter zur Transparenz.
// Reines Nachschlagen: Das Modul ist nirgends in die Kostenerfassung eingehängt; gemessene Kosten kommen weiter aus den konfigurierten
// Preisen (PRICE_<ANBIETER>_*), unbekannte Kosten bleiben unbekannt (ADR-AI-004). Schätzungen sind immer als Schätzung gekennzeichnet.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const FILE = fileURLToPath(new URL('../pricing/cost-matrix.json', import.meta.url));
let cached = null;

export function loadMatrix(file = FILE) {
  if (file === FILE && cached) return cached;
  const m = JSON.parse(readFileSync(file, 'utf8'));
  if (file === FILE) cached = m;
  return m;
}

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
