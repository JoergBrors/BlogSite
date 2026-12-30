// Deterministische, konfigurierbare Priorisierung (ADR-AI-012, ADR-AI-001: regelbasiert, keine KI). Unbekannte Signale bleiben „unbekannt“ und zählen nie als 0 (ADR-AI-004).
// Nicht auf CVEs festgelegt: ein Profil ist eine Liste von Signalen mit Gewicht; das Standardprofil ist neutral (Aktualität, Vertrauen, Anreicherung).
export const PROFILES = {
  neutral: [
    { signal: 'recency', weight: 3 }, { signal: 'trust', weight: 2 }, { signal: 'enriched', weight: 1 },
  ],
  security: [
    { signal: 'kev', weight: 40 }, { signal: 'exploited', weight: 25 }, { signal: 'cvss', weight: 15 }, { signal: 'epss', weight: 10 },
    { signal: 'vendorPriority', weight: 5 }, { signal: 'recency', weight: 3 }, { signal: 'trust', weight: 2 }, { signal: 'enriched', weight: 1 },
  ],
};
const num = (v) => (v === '' || v === null || v === undefined ? null : (Number.isFinite(Number(v)) ? Number(v) : null));
const attrs = (i) => ({ ...(i.attributes ?? {}), ...Object.fromEntries((i.enrich ?? []).flatMap((e) => Object.entries(e.attributes ?? {}))), ...Object.fromEntries((i.knowledge?.results ?? []).flatMap((r) => Object.entries(r.data ?? {}))) });
const flag = (a, ...keys) => { for (const k of keys) { const v = a[k]; if (v === true || v === 1 || /^(true|yes|ja|1)$/i.test(String(v ?? ''))) return true; if (v === false || v === 0 || /^(false|no|nein|0)$/i.test(String(v ?? '')) && v !== '') return false; } return null; };
/** Signalwert 0..1 oder null (unbekannt). */
export const SIGNALS = {
  kev: (i, a) => { const f = flag(a, 'kev', 'knownExploited', 'known_exploited', 'inKev'); if (f !== null) return f ? 1 : 0; return /kev/i.test(String(i.source ?? i.source_id ?? '')) ? 1 : null; },
  exploited: (i, a) => { const f = flag(a, 'exploited', 'activelyExploited', 'actively_exploited'); return f === null ? null : f ? 1 : 0; },
  cvss: (i, a) => { const v = num(a.cvss ?? a.cvssScore ?? a.cvss_score ?? a.baseScore); return v === null ? null : Math.max(0, Math.min(10, v)) / 10; },
  epss: (i, a) => { const v = num(a.epss ?? a.epssScore); return v === null ? null : Math.max(0, Math.min(1, v)); },
  vendorPriority: (i, a, o) => { const v = String(i.vendor ?? '').toLowerCase(); if (!v || !o.vendors?.length) return null; return o.vendors.map((x) => String(x).toLowerCase()).includes(v) ? 1 : 0; },
  recency: (i, a, o) => { const t = Date.parse(i.updated_at ?? i.published_at ?? ''); if (!Number.isFinite(t)) return null; const days = Math.max(0, ((o.now ?? Date.now()) - t) / 864e5); return Math.max(0, 1 - days / (o.horizonDays ?? 30)); },
  trust: (i) => ({ high: 1, medium: 0.6, low: 0.2 })[String(i.trust_level ?? '').toLowerCase()] ?? null,
  enriched: (i) => { const s = i.knowledge?.enrichmentStatus; return s ? ({ complete: 1, partial: 0.5, failed: 0, none: 0 })[s] ?? null : null; },
};
/** Bewertet einen Eintrag: score (gewichteter Mittelwert nur der bekannten Signale; Unbekanntes fließt nicht als 0 ein, `known` zeigt den Anteil bekannter Gewichte), unknown[] für fehlende Signale und reasons[] für die Erklärung. */
export function scoreOf(i, { profile = 'neutral', weights = null, ...o } = {}) {
  const list = (weights ?? PROFILES[profile] ?? PROFILES.neutral); const a = attrs(i); const reasons = [], unknown = []; let sum = 0, total = 0, all = 0;
  for (const { signal, weight } of list) {
    const fn = SIGNALS[signal]; if (!fn || !(weight > 0)) continue;
    all += weight; const v = fn(i, a, o);
    if (v === null) { unknown.push(signal); continue; }
    total += weight; sum += weight * v; if (v > 0) reasons.push(`${signal}=${Math.round(v * 100) / 100}×${weight}`);
  }
  return { score: total ? Math.round((sum / total) * 1000) / 1000 : 0, known: all ? Math.round((total / all) * 100) / 100 : 0, unknown, reasons };
}
/** Sortiert stabil absteigend nach Punktzahl (Gleichstand: bekannte Signale, dann Datum, dann Kennung); die Auswahl bleibt erklärbar (_rank). */
export function rankItems(items, opts = {}) {
  return items.map((i, n) => ({ i, n, r: scoreOf(i, opts) }))
    .sort((x, y) => y.r.score - x.r.score || y.r.known - x.r.known || String(y.i.published_at ?? '').localeCompare(String(x.i.published_at ?? '')) || x.n - y.n)
    .map(({ i, r }) => ({ ...i, _rank: r }));
}
