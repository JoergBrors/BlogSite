// Quality Gate (ADR-CATALOG-030, AP6): deterministische, konfigurierbare Qualitätsberichte je Quelle, Anreicherungsregel und Komponente.
// Regeln: kein Durchschnitt (Gesamturteil = schlechtester Befund), kritische Befunde gleichen nichts aus, Unbekanntes bleibt `unknown` (nie 0),
// jede Aussage trägt Stichproben mit Quelle als Beleg, Kosten sind geschätzt/gemessen getrennt und bei Unkenntnis `null`.
import { readFileSync } from 'node:fs';
import { AGENT_VERSION, BUILD_COMMIT } from '../runtime-info.mjs';
import { VERSION as TABLE_VERSION } from './adapters/html-table.mjs';
import { VERSION as PDF_VERSION } from './adapters/pdf.mjs';
import { linkPolicyHash } from './deeplink.mjs';
import { factSchemaHash } from './enrich/lifecycle.mjs';
import { classificationGaps } from './deeplink.mjs';

export const PROFILE = JSON.parse(readFileSync(new URL('./quality-profile.json', import.meta.url), 'utf8'));
export const VERDICTS = ['pass', 'unknown', 'fail', 'not_applicable'];
const RANK = { pass: 0, not_applicable: 0, unknown: 1, warn: 1.5, fail: 2 }; // warn: nichtkritische Qualitätswarnung (Schweregrad „warning“), blockiert nicht // not_applicable: Prüfung wird hier nicht benötigt (mit Begründung) – weder bestanden noch unbekannt
const worst = (list) => list.reduce((w, c) => (RANK[c.verdict] > RANK[w] ? c.verdict : w), 'pass');
const merge = (base, over) => { const o = structuredClone(base); for (const [k, v] of Object.entries(over ?? {})) o[k] = v && typeof v === 'object' && !Array.isArray(v) ? merge(o[k] ?? {}, v) : v; return o; };
const rate = (n, d) => (d > 0 ? +(n / d).toFixed(3) : null);
const PRIVATE = /(^|\.)(localhost|local|internal|lan|home|corp|intranet)$|^(10|127|169\.254|192\.168)\.|^172\.(1[6-9]|2\d|3[01])\./i;
const SECRETISH = /secret|passw|credential|api[-_]?key|token|authorization|bearer/i;

/** @param {{id:string,scope:string,value:any,threshold?:any,op?:string,critical?:boolean,evidence?:any[],why?:string}} c */
function check(c) {
  let verdict;
  if (c.na) verdict = 'not_applicable';
  else if (c.value === null || c.value === undefined) verdict = 'unknown';
  else if (c.op === 'min') verdict = c.value >= c.threshold ? 'pass' : 'fail';
  else if (c.op === 'max') verdict = c.value <= c.threshold ? 'pass' : 'fail';
  else if (c.op === 'zero') verdict = c.value === 0 ? 'pass' : 'fail';
  else verdict = c.value === true ? 'pass' : 'fail';
  return { ...c, verdict, evidence: (c.evidence ?? []).slice(0, 3) };
}

/**
 * Gates für strukturierte Fakten (ADR-CATALOG-031, M9). Nur wirksam, wenn der Catalog Faktenschemas hat; sonst not_applicable.
 * Nachweis nur durch tatsächlich aus abgerufenen Dokumenten gelesene Zeilen: ohne Deep-Link-Lauf bleibt alles unknown, nie pass.
 */
/**
 * Dokumentbezogene Gates (Regressionskorrektur): Kürzung ausdrücklich gemeldet, Klassifikation vollständig, Elterndatensatz verknüpft,
 * Dokumente fremder Klassen/Saisons nicht abgerufen. Ohne Ausführung der Deep-Link-Stufe: nicht anwendbar bzw. unknown, nie PASS.
 */
export function docChecks(def, dl) {
  const base = { scope: 'component' }; const lp = def?.linkPolicy; const on = !!lp?.enabled; const docs = dl?.out?.documents ?? [];
  const ids = ['documents_not_truncated', 'documents_classified', 'documents_parent_linked', 'documents_in_scope'];
  if (!on) return ids.map((id) => check({ id, ...base, na: true, value: null, why: 'Link-Richtlinie nicht aktiv' }));
  const ok = docs.filter((x) => x.code === 'ok'); if (!dl || dl.status === 'skipped' || !ok.length) return ids.map((id) => check({ id, ...base, value: null, why: 'Keine abgerufenen Dokumente im Lauf: nicht belegt' }));
  const cl = lp.classify; const wantClass = !!cl?.class; const wantType = !!cl?.docType; const wantSeason = !!cl?.season;
  const gaps = ok.map((x) => classificationGaps(lp, x)); const gapped = gaps.filter((g) => g.missing.length || g.conflicts.length); const validityUnknown = gaps.filter((g) => g.validity === 'unknown'); const crossSeason = gaps.filter((g) => g.validity === 'cross_season');
  const trunc = ok.filter((x) => x.truncated === true); const unclassified = gapped; const noParent = ok.filter((x) => !x.parent);
  const prefer = (lp.prefer ?? []).filter((p) => p.weight < 0).map((p) => p.match); const foreign = ok.filter((x) => prefer.some((m) => x.url.toLowerCase().includes(m)));
  return [
    check({ id: 'documents_not_truncated', ...base, value: trunc.length, threshold: 0, op: 'max', evidence: trunc.slice(0, 3).map((x) => ({ url: x.url })), why: trunc.length ? `${trunc.length} Dokument(e) ausdrücklich gekürzt (mehr als 200 Abschnitte); Kürzung ist in truncated/originalChars ausgewiesen` : 'kein Dokument gekürzt (lange Abschnitte werden verlustfrei geteilt)' }),
    check({ id: 'documents_classified', ...base, na: !(wantClass || wantType || wantSeason), value: unclassified.length, threshold: 0, op: 'max', evidence: [{ documents: unclassified.slice(0, 5).map((g) => ({ url: g.url, docType: g.docType, missing: g.missing, conflicts: g.conflicts.map((c) => ({ field: c.field, kind: c.kind, values: c.values.map((v) => v.value) })) })), fullEvidence: 'engineering_evidence section=classification', classifiedOk: ok.length - unclassified.length, total: ok.length, notApplicableDeclared: gaps.filter((g) => Object.keys(g.notApplicable).length).length }], why: unclassified.length ? `${unclassified.length} von ${ok.length} Dokument(en) nicht vollständig klassifiziert: ${unclassified.slice(0, 5).map((g) => `${(() => { try { return new URL(g.url).pathname; } catch { return g.url; } })()} [fehlt ${g.missing.join('/') || '–'}${g.conflicts.length ? `; Konflikt ${g.conflicts.map((c) => `${c.field}=${c.values.map((v) => v.value).join('≠')}`).join(',')}` : ''}]`).join('; ')}` : `alle ${ok.length} Dokument(e) gemäß linkPolicy.classify klassifiziert (nicht anwendbare Felder mit Begründung: ${gaps.filter((g) => Object.keys(g.notApplicable).length).length})` }),
    ...(cl?.requirements ? [check({ id: 'documents_validity_known', ...base, value: validityUnknown.length ? null : true, evidence: [{ unknownValidity: validityUnknown.map((g) => g.url).slice(0, 10), crossSeason: crossSeason.map((g) => g.url).slice(0, 10) }], why: validityUnknown.length ? `${validityUnknown.length} Dokument(e) mit unbekannter Gültigkeit (z. B. Reglement): keine Saison erfunden, nicht als PASS gewertet` : `Gültigkeit aller Dokumente belegt (${crossSeason.length} ausdrücklich saisonübergreifend)` })] : []),
    check({ id: 'documents_parent_linked', ...base, value: noParent.length, threshold: 0, op: 'max', evidence: noParent.slice(0, 3).map((x) => ({ url: x.url })), why: `${noParent.length} von ${ok.length} Dokument(en) ohne übergeordneten Datensatz (parentUrl)` }),
    check({ id: 'documents_in_scope', ...base, na: !prefer.length, value: foreign.length, threshold: 0, op: 'max', evidence: foreign.slice(0, 3).map((x) => ({ url: x.url })), why: `${foreign.length} Dokument(e) entsprechen abgewerteten Bausteinen (prefer mit negativem Gewicht)` }),
  ];
}

/**
 * Konfigurierbare Erwartungen (`expectations`, ADR-CATALOG-032): erwartete Faktenzahlen je Typ (min/max) und Dokumentabdeckung je Klasse/DocType/Content-Type/Saison.
 * Ohne Deep-Link-Lauf bleibt jede Erwartung `unknown` (nie PASS); ohne Erwartungen im Catalog `not_applicable`.
 */
export function expectationChecks(def, dl) {
  const ex = def?.expectations; const base = { scope: 'component' };
  const ids = ['expectations_facts', 'expectations_documents'];
  if (!ex) return ids.map((id) => check({ id, ...base, na: true, value: null, why: 'Catalog definiert keine expectations' }));
  const ran = !!dl && dl.status !== 'skipped'; const unknown = (id, why) => check({ id, ...base, value: null, why });
  const out = [];
  if (!ex.facts) out.push(check({ id: 'expectations_facts', ...base, na: true, value: null, why: 'keine Faktenerwartung' }));
  else if (!ran || !dl.out?.facts) out.push(unknown('expectations_facts', 'Fakten nicht geprüft: Deep-Link-Stufe nicht ausgeführt (kein Nachweis, kein PASS)'));
  else { const by = dl.out.facts.byType ?? {}; const bad = []; const all = []; for (const [t, r] of Object.entries(ex.facts)) { const n = by[t] ?? 0; const fail = n < (r.min ?? 0) || (r.max != null && n > r.max); all.push({ type: t, found: n, min: r.min ?? 0, max: r.max ?? null, ok: !fail }); if (fail) bad.push({ type: t, found: n, min: r.min ?? 0, max: r.max ?? null }); }
    out.push(check({ id: 'expectations_facts', ...base, value: bad.length, threshold: 0, op: 'max', critical: true, evidence: [{ values: all, byType: by }], why: bad.length ? `Erwartete Faktenzahl verfehlt: ${bad.map((b) => `${b.type} ${b.found} (erwartet ${b.min}${b.max != null ? `–${b.max}` : '+'})`).join('; ')}` : 'erwartete Faktenzahlen je Typ erfüllt' })); }
  const dx = ex.documents;
  if (!dx) out.push(check({ id: 'expectations_documents', ...base, na: true, value: null, why: 'keine Dokumenterwartung' }));
  else if (!ran) out.push(unknown('expectations_documents', 'Dokumente nicht geprüft: Deep-Link-Stufe nicht ausgeführt (kein Nachweis, kein PASS)'));
  else { const ok = (dl.out?.documents ?? []).filter((x) => x.code === 'ok'); const bad = []; const all = [];
    const need = (label, n, min) => { all.push({ scope: label, found: n, min, ok: n >= min }); if (n < min) bad.push({ scope: label, found: n, min }); };
    if (dx.min != null) need('gesamt', ok.length, dx.min);
    for (const [dim, key] of [['byClass', 'docClass'], ['byDocType', 'docType'], ['bySeason', 'season']]) for (const [v, r] of Object.entries(dx[dim] ?? {})) need(`${dim}:${v}`, ok.filter((x) => String(x[key]) === String(v)).length, r.min);
    for (const [v, r] of Object.entries(dx.byContentType ?? {})) need(`byContentType:${v}`, ok.filter((x) => (x.type ?? x.contentType) === v).length, r.min);
    out.push(check({ id: 'expectations_documents', ...base, value: bad.length, threshold: 0, op: 'max', critical: true, evidence: [{ values: all }], why: bad.length ? `Erwartete Dokumentabdeckung verfehlt: ${bad.map((b) => `${b.scope} ${b.found} (erwartet ≥${b.min})`).join('; ')}` : `Dokumentabdeckung erfüllt (${ok.length} Dokument(e))` })); }
  return out;
}

/** Vergleich x.y.z (fehlende Teile = 0). */
const cmpVer = (a, b) => { const p = (v) => String(v).split('.').map((n) => parseInt(n, 10) || 0); const x = p(a); const y = p(b); for (let i = 0; i < 3; i++) if ((x[i] ?? 0) !== (y[i] ?? 0)) return (x[i] ?? 0) - (y[i] ?? 0); return 0; };
const MIN_AGENT = (() => { try { return JSON.parse(readFileSync(new URL('./structured-schemas.json', import.meta.url), 'utf8')).adapters.minimumAgentVersion ?? null; } catch { return null; } })();
/**
 * Nachweis der Runtime und der Lebenszyklus-Hashes im Report: Agent-Version gegen die von der Discovery geforderte Mindestversion,
 * Build-Commit (unbekannt wird ausgewiesen, nie geraten), Adapter-Versionen sowie Link-Richtlinien- und Faktenschema-Hash der geprüften Konfiguration.
 */
export function runtimeChecks(def) {
  const base = { scope: 'component' }; const ad = { 'html.table': TABLE_VERSION, 'pdf.text': PDF_VERSION, 'pdf.table': PDF_VERSION };
  const lp = def?.linkPolicy?.enabled ? linkPolicyHash(def.linkPolicy) : 'off';
  return [
    check({ id: 'runtime_compatible', ...base, value: MIN_AGENT ? cmpVer(AGENT_VERSION, MIN_AGENT) >= 0 : null, critical: true, evidence: [{ agentVersion: AGENT_VERSION, required: MIN_AGENT, build: BUILD_COMMIT ?? 'unbekannt (AGENT_BUILD_COMMIT/BUILD_COMMIT nicht gesetzt)' }], why: MIN_AGENT ? `Agent ${AGENT_VERSION}, Capability verlangt mindestens ${MIN_AGENT}; Build-Commit ${BUILD_COMMIT ?? 'unbekannt'}` : 'Mindestversion der Capability nicht lesbar' }),
    check({ id: 'lifecycle_hashes', ...base, na: !(def?.factSchemas?.length || def?.linkPolicy?.enabled), value: true, evidence: [{ linkPolicyHash: lp, factSchemaHash: factSchemaHash(def?.factSchemas), adapterVersions: ad }], why: 'Hashes der geprüften Konfiguration und Adapter-Versionen dieses Laufs (Grundlage der Stale-Erkennung)' }),
  ];
}

export function factChecks(def, dl) {
  const schemas = (def?.factSchemas ?? []).filter((s) => s.extract); const base = { scope: 'component' };
  const none = (id, why) => check({ id, ...base, na: true, value: null, why });
  if (!schemas.length) return ['facts_extracted', 'facts_rows_valid', 'facts_required_fields', 'facts_conflicts', 'facts_freshness', 'facts_mcp_readable', 'facts_server_replay'].map((id) => none(id, 'Catalog hat keine Faktenschemas (factSchemas)'));
  const f = dl?.out?.facts; const ran = !!dl && dl.status !== 'skipped' && !!f;
  const unknown = (id, why) => check({ id, ...base, value: null, why });
  if (!ran) return ['facts_extracted', 'facts_rows_valid', 'facts_required_fields', 'facts_conflicts', 'facts_freshness', 'facts_mcp_readable', 'facts_server_replay'].map((id) => unknown(id, dl?.na ?? 'Fakten nicht geprüft: Deep-Link-Stufe nicht ausgeführt (kein Nachweis, kein PASS)'));
  const total = f.extracted + f.rejectedRows; const types = schemas.map((s) => s.type); const matched = Object.keys(f.matched ?? {}); const missingTypes = matched.filter((t) => !(f.byType?.[t] > 0)); const unmatched = types.filter((t) => !matched.includes(t)); // nur Schemas mit passendem abgerufenem Dokument zählen; nicht zugeordnete werden ausgewiesen
  const withValidity = schemas.some((s) => s.validity?.untilField); const rp = f.replay;
  return [
    check({ id: 'facts_extracted', ...base, value: f.documentsWithSchema > 0 ? missingTypes.length === 0 : f.documents > 0 ? false : null, critical: true, evidence: [{ documents: f.documents, withSchema: f.documentsWithSchema, tables: f.tables, extracted: f.extracted, byType: f.byType, missingTypes, notMatchedInThisRun: unmatched, issues: f.issues.slice(0, 5) }], why: missingTypes.length ? `Kein Fakt für Schema ${missingTypes.join(', ')} extrahiert (Tabelle/URL/Spalten prüfen).` : f.documentsWithSchema ? `${f.extracted} Fakten aus ${f.documentsWithSchema} Dokument(en) gelesen${unmatched.length ? `; in diesem Lauf kein Dokument für ${unmatched.join(', ')}` : ''}.` : 'Kein abgerufenes Dokument passt zu einem Faktenschema (urlMatch/sourceIds prüfen).' }),
    check({ id: 'facts_rows_valid', ...base, na: !total, value: total ? +(f.rejectedRows / total).toFixed(4) : null, threshold: 0.05, op: 'max', evidence: f.rejectedRows ? [{ fieldErrors: f.fieldErrors ?? {}, samples: (f.rejectedSamples ?? []).slice(0, 10) }] : [], why: `${f.rejectedRows} von ${total} Zeilen verworfen (Einzelzeilenfehler)${f.rejectedRows ? `; Feldfehler: ${Object.entries(f.fieldErrors ?? {}).slice(0, 6).map(([k, n]) => `${k}×${n}`).join(', ')}` : ''}` }),
    check({ id: 'facts_required_fields', ...base, value: f.missingRequired, threshold: 0, op: 'max', why: 'Zeilen ohne Pflichtfeld werden verworfen und hier gezählt' }),
    check({ id: 'facts_conflicts', ...base, value: f.conflicts + (rp?.conflicts ?? 0), threshold: 0, op: 'max', why: 'gleicher natürlicher Schlüssel mit abweichendem Inhalt (im Lauf bzw. gegen anderen Quelle)' }),
    check({ id: 'facts_freshness', ...base, na: !withValidity, value: withValidity ? f.expired : null, threshold: 0, op: 'max', why: withValidity ? `${f.expired} Fakt(en) mit abgelaufener Gültigkeit (validity.untilField < heute); Reglement-Fakten gelten nie automatisch als aktuell` : 'Kein Schema mit Gültigkeitsfeld: Aktualität der Fakten wird nicht bewertet' }),
    check({ id: 'facts_mcp_readable', ...base, value: rp ? (rp.mcp ? rp.mcp.status === 'ok' : null) : null, why: rp?.mcp ? `MCP ${rp.mcp.tool}: ${rp.mcp.returned} von ${rp.mcp.total} Fakten abrufbar (Rollback-Replay)` : 'kein MCP-Abruf der Fakten nachgewiesen (Server-Replay fehlt)' }),
    check({ id: 'facts_server_replay', ...base, value: rp ? rp.status === 'ok' && (rp.stored ?? 0) > 0 : null, why: rp ? `Server-Replay: ${rp.inserted} neu, ${rp.unchanged} unverändert, ${rp.conflicts} Konflikte, ${Object.values(rp.rejected ?? {}).reduce((a, b) => a + b, 0)} abgelehnt; Rücklesen ${rp.stored}` : 'Server-Replay nicht ausgeführt (nicht verifiziert)' }),
  ];
}

/** Sicherheits- und Berechtigungsprüfung der Konfiguration (deterministisch, immer kritisch). */
export function securityChecks(def) {
  const out = []; const bad = [];
  const walk = (o, path) => { if (!o || typeof o !== 'object') return; for (const [k, v] of Object.entries(o)) { if (SECRETISH.test(k) && !/^(secretRef|authRef)$/.test(k)) bad.push(`${path}.${k}`); walk(v, `${path}.${k}`); } };
  walk(def, 'def');
  out.push(check({ id: 'no_credentials_in_config', scope: 'security', value: bad.length, op: 'zero', critical: true, evidence: bad.map((b) => ({ at: b })) }));
  const urls = (def.sources ?? []).map((s) => ({ id: s.id, url: s.url })).filter((s) => s.url);
  const hosts = (def.enrichment?.rules ?? []).flatMap((r) => (r.http?.allowedHosts ?? []).map((h) => ({ id: r.id, url: `https://${h}/` })));
  const unsafe = [];
  for (const x of [...urls, ...hosts]) { let u; try { u = new URL(String(x.url).replace(/\{[^}]*\}/g, 'x')); } catch { unsafe.push({ at: x.id, why: 'ungültige Adresse' }); continue; } if (u.protocol !== 'https:') unsafe.push({ at: x.id, why: 'kein https' }); else if (u.username || u.password) unsafe.push({ at: x.id, why: 'Zugangsdaten in der Adresse' }); else if (PRIVATE.test(u.hostname) || /^[\d.]+$/.test(u.hostname) || u.hostname.includes('*')) unsafe.push({ at: x.id, why: 'lokale/private Adresse, IP oder Platzhalter' }); }
  out.push(check({ id: 'only_public_https_hosts', scope: 'security', value: unsafe.length, op: 'zero', critical: true, evidence: unsafe }));
  out.push(check({ id: 'no_automatic_publication', scope: 'security', value: !JSON.stringify(def).match(/"(autoPublish|publish)"\s*:\s*true/), critical: true }));
  return out;
}

/** Ursachenklassen eines Befunds: unterscheiden Konfiguration, echte Quelldaten, unvollständige/fehlende Fixtures und Laufzeitfehler. */
export const CAUSES = ['config_mapping_missing', 'source_data', 'fixture_incomplete', 'fixture_missing', 'runtime', 'not_applicable_identifier_source'];
/** Pipeline-Stufe je Prüfung (für Belege). */
const STAGE_OF = { reachable: 'fetch', records: 'parsing', freshness_days: 'normalization', date_coverage: 'normalization', url_coverage: 'normalization', duplicate_rate: 'deduplication', mapping_complete: 'mapping', failed_rate: 'enrichment', provenance: 'enrichment' };
const FIELD_OF = { url_coverage: 'canonical_url', date_coverage: 'published_at', freshness_days: 'published_at', duplicate_rate: 'external_id', mapping_complete: 'mapping', records: 'records' };
const PRIMARY_ID = /^(CVE-\d{4}-\d{4,7}|GHSA(?:-[2-9cfghjmpqrvwx]{4}){3})$/i;

/** @param {object} d Ergebnis von runDryRun @param {object} def Definition @param {object} [p] Profilüberschreibung @param {{now?:number, probes?:object[]}} [o] */
export function evaluate(d, def, p = {}, o = {}) {
  const prof = merge(PROFILE, p); const now = o.now ?? Date.now(); const recs = d.recordsOut ?? [];
  const sources = (d.sources ?? []).map((s) => {
    const rs = recs.filter((r) => r.src === s.id); const n = rs.length; const dates = rs.map((r) => Date.parse(r.published ?? r.updated ?? '')).filter(Number.isFinite);
    const dayAge = (ds) => (ds.length ? +((now - Math.max(...ds)) / 86_400_000).toFixed(1) : null);
    const age = dayAge(dates); const ev = (list) => list.slice(0, 3).map((r) => ({ src: s.id, id: r.id, url: r.url, title: r.title }));
    const sd = (def.sources ?? []).find((x) => x.id === s.id); const fixtureRun = d.mode === 'fixture';
    const hasMap = (f) => ['rss', 'atom'].includes(s.type) || Boolean(sd?.rules?.map?.[f]); // rss/atom liefern Adresse und Datum nativ; json/csv nur über das Mapping
    const identifierOnly = n > 0 && rs.every((r) => PRIMARY_ID.test(String(r.id ?? '').trim())); // Kennungsquelle (NVD, KEV, EPSS, CVE Program): Datensätze werden über die Kennung referenziert
    /** Ursache eines nicht bestandenen Datenqualitätschecks bestimmen und das Urteil ehrlich einordnen (Fixture ≠ reale Quelle, Konfiguration ≠ Daten). */
    const fr = sd?.freshness ?? null; const FRESH_DEFAULT = { news: prof.freshness.maxAgeDays, events: 365, reglements: 730, facts: 90, documents: 365 }; // historical: keine Aktualitätsgrenze
    const maxAge = fr?.maxAgeDays ?? FRESH_DEFAULT[fr?.kind] ?? prof.freshness.maxAgeDays;
    const basis = fr?.basis ?? (fr?.kind === 'historical' ? 'none' : 'published'); // Bezugsdatum der Aktualität; Standard wie bisher: Veröffentlichungsdatum
    const sev = fr?.severity ?? 'error'; // error (Standard, wie bisher: fail), warning (nichtkritisch, warn), critical (blockiert)
    const fresh = (() => { // { value, threshold, why } je Strategie; verified_at/fetched_at gelten nie als inhaltliche Aktualisierung, außer die Quelle wählt basis=verified ausdrücklich
      const ds = (f) => rs.map((r) => Date.parse(r[f] ?? '')).filter(Number.isFinite);
      if (basis === 'none') return { na: true, why: 'Keine Altersgrenze für diese Quelle (historische Daten).' };
      if (basis === 'updated') return { value: dayAge(rs.map((r) => Date.parse(r.updated ?? r.published ?? '')).filter(Number.isFinite)), threshold: maxAge, why: 'Bezug: Änderungsdatum (updated_at, sonst published_at).' };
      if (basis === 'verified') return { value: s.verifiedAt ? 0 : null, threshold: maxAge, why: 'Bezug: letzte erfolgreiche Quellenprüfung (verified_at) – sagt nichts über den Inhalt aus.' };
      if (basis === 'season') { const [fm, fd] = String(fr?.season?.from ?? '01-01').split('-').map(Number); const nd = new Date(now); let st = Date.UTC(nd.getUTCFullYear(), fm - 1, fd); if (st > now) st = Date.UTC(nd.getUTCFullYear() - 1, fm - 1, fd); const sinceStart = +((now - st) / 86_400_000).toFixed(1); return { value: age, threshold: sinceStart, why: `Bezug: Saison ab ${String(fr?.season?.from ?? '01-01')}: der neueste Eintrag muss seit Saisonbeginn (${sinceStart} Tage) entstanden sein.` }; }
      if (basis === 'validity') { const e = ds('effective'); return { value: e.length ? (Math.max(...e) <= now ? dayAge(e) : null) : null, threshold: fr?.validityDays ?? 36500, why: `Bezug: Gültigkeit (effective_at${fr?.validityDays ? `, ${fr.validityDays} Tage` : ', unbefristet'}).` }; }
      return { value: age, threshold: maxAge, why: 'Bezug: Veröffentlichungsdatum (published_at).' };
    })();
    const applied = { src: s.id, kind: fr?.kind ?? 'news', basis, thresholdDays: fresh.na ? null : (fresh.threshold ?? maxAge), severity: sev, configured: Boolean(fr), ...(fr?.season ? { season: fr.season } : {}), ...(fr?.validityDays ? { validityDays: fr.validityDays } : {}) }; // tatsächlich angewendete Strategie (Standardwerte sichtbar, configured=false)
    const classify = (c) => {
      if (c.id === 'freshness_days' && fresh.na) return { ...c, verdict: 'not_applicable', cause: 'historical_source', why: fresh.why };
      if (c.id === 'freshness_days' && c.verdict === 'fail' && sev !== 'error') return { ...c, verdict: sev === 'warning' ? 'warn' : 'fail', severity: sev, ...(sev === 'critical' ? { critical: true } : {}), cause: 'freshness', field: FIELD_OF.freshness_days, why: `${fresh.why} Grenze überschritten (Schweregrad ${sev}).` };
      if (c.verdict !== 'fail') return c;
      const field = FIELD_OF[c.id] ?? null;
      if (c.id === 'reachable' && s.transport && !s.fixtureMissing) return { ...c, cause: 'transport', field: null, why: `Transportfehler (${s.transport.code}, Stufe ${s.transport.stage}, ${s.transport.retryable ? 'wiederholbar' : 'nicht wiederholbar'}): ${s.transport.hint} Laufzeit-/Transportbefund, kein Datenqualitätsfehler der Quelle.`, transport: s.transport };
      if (s.fixtureMissing) return { ...c, verdict: 'unknown', cause: 'fixture_missing', why: 'Für diese Quelle fehlt der Fixture-Eintrag: nicht geprüft, kein Befund zur realen Quelle.' };
      if (['url_coverage', 'date_coverage'].includes(c.id) && field && !hasMap(field)) {
        if (c.id === 'url_coverage' && identifierOnly) return { ...c, verdict: 'not_applicable', cause: 'not_applicable_identifier_source', why: 'Kennungsquelle: Die Datensätze werden über ihre Kennung (z. B. CVE) referenziert; die Quelle liefert keine eigene Adresse.' };
        return { ...c, cause: 'config_mapping_missing', field, why: `Das Mapping der Quelle enthält kein Feld ${field}; Konfiguration ergänzen (kein Datenqualitätsfehler der Quelle).` };
      }
      return { ...c, cause: 'source_data', field };
    };
    const checks = [
      check({ id: 'reachable', scope: s.id, value: !/^(network|blocked|robots_disallowed|too_large|invalid|rate_limited|empty_response|lookup_needs_key|http_\d+)$/.test(s.code), critical: true, evidence: s.code === 'ok' || ['schema', 'format'].includes(s.code) ? [] : [{ src: s.id, code: s.code, ...(s.transport ? { transport: { code: s.transport.code, stage: s.transport.stage, retryable: s.transport.retryable, status: s.transport.status, bytes: s.transport.bytes, ms: s.transport.ms, attempts: s.transport.attempts, cause: s.transport.causes?.[0]?.code ?? null } } : {}) }] }),
      check({ id: 'records', scope: s.id, value: ['ok', 'schema'].includes(s.code) ? s.kept : null, threshold: prof.source.minRecords, op: 'min' }),
      check({ id: 'freshness_days', scope: s.id, value: fresh.na ? null : fresh.value, na: fresh.na, threshold: fresh.threshold ?? maxAge, op: 'max', why: fresh.why, evidence: ev(rs.slice(0, 1)) }),
      check({ id: 'date_coverage', scope: s.id, value: n ? rate(rs.filter((r) => r.published || r.updated).length, n) : null, threshold: prof.source.minDateCoverage, op: 'min', evidence: ev(rs.filter((r) => !r.published && !r.updated)) }),
      check({ id: 'url_coverage', scope: s.id, value: n ? rate(rs.filter((r) => r.url).length, n) : null, threshold: prof.source.minUrlCoverage, op: 'min', evidence: ev(rs.filter((r) => !r.url)) }),
      check({ id: 'duplicate_rate', scope: s.id, value: s.total ? rate(s.dups, s.total) : null, threshold: prof.source.maxDuplicateRate, op: 'max' }),
      check({ id: 'mapping_complete', scope: s.id, value: s.code === 'schema' ? false : s.code === 'ok' ? (s.total ? s.invalid === 0 : null) : null, evidence: s.invalid ? [{ src: s.id, unmappable: s.invalid }] : [] }),
    ].map(classify);
    return { id: s.id, type: s.type, appliedFreshness: applied, verdict: worst(checks), checks, unknown: checks.filter((c) => c.verdict === 'unknown').map((c) => c.id) };
  });
  const rules = Object.entries(d.rules ?? {}).map(([id, m]) => {
    const total = (m.ok ?? 0) + (m.failed ?? 0) + (m.unavailable ?? 0); const rr = (def.enrichment?.rules ?? []).find((r) => r.id === id);
    // Aufgeschoben ist nicht fehlgeschlagen. Unavailable bleibt als erfolgloser tatsächlicher Versuch im Nenner/Zähler.
    // Ohne ausgeführten Versuch: unknown statt falschem PASS; alle Status bleiben als Messwerte sichtbar.
    const failures = (m.failed ?? 0) + (m.unavailable ?? 0);
    const evidence = Object.entries(m.statusCodes ? { ...m.statusCodes.failed, ...m.statusCodes.unavailable } : (m.codes ?? {})).filter(([c]) => !['ok', 'limit', 'cache_miss', 'no_input', 'condition_false'].includes(c)).map(([code, n]) => ({ rule: id, code, n }));
    const counts = { attempted: total, ok: m.ok ?? 0, failed: m.failed ?? 0, unavailable: m.unavailable ?? 0, deferred: m.deferred ?? 0, skipped: m.skipped ?? 0, noInput: m.statusCodes?.skipped?.no_input ?? m.codes?.no_input ?? 0 };
    const checks = [check({ id: 'failed_rate', scope: id, value: total ? rate(failures, total) : null, threshold: prof.rule.maxFailedRate, op: 'max', evidence: [...evidence.slice(0, 2), counts], why: `Ausgeführt: ${total}; erfolgreich: ${counts.ok}; fehlgeschlagen: ${counts.failed}; nicht verfügbar: ${counts.unavailable}; aufgeschoben: ${counts.deferred}; übersprungen: ${counts.skipped} (davon ohne Eingangsdaten: ${counts.noInput}).` }),
      check({ id: 'provenance', scope: id, value: rr ? rr.output?.includeProvenance === true : null, critical: false }),
      check({ id: 'cost_known', scope: id, na: true, value: null, why: 'Regel ohne Modellaufruf: Geldkosten entstehen nicht; Requests und Bytes sind gemessen' })];
    return { id, type: rr?.type ?? null, verdict: worst(checks.filter((c) => c.id !== 'cost_known')), measured: { requests: m.requests ?? 0, cacheHits: m.cacheHits ?? 0, bytes: m.bytes ?? 0, ms: m.ms ?? 0, ok: m.ok ?? 0, failed: m.failed ?? 0, unavailable: m.unavailable ?? 0, deferred: m.deferred ?? 0, skipped: m.skipped ?? 0, attempted: total, noInput: counts.noInput }, checks, unknown: checks.filter((c) => c.verdict === 'unknown').map((c) => c.id) };
  });
  const PRIMARY = /^(CVE-\d{4}-\d{4,7}|GHSA(?:-[2-9cfghjmpqrvwx]{4}){3})$/i; // nur Datensätze, deren eigene Kennung die Schwachstelle ist, sind vergleichbar (Erwähnungen in Titeln anderer Beiträge nicht)
  const byId = new Map(); for (const r of recs) { const m = PRIMARY.exec(String(r.id ?? '').trim()); if (m) { const k = String(r.id).toUpperCase(); (byId.get(k) ?? byId.set(k, []).get(k)).push(r); } }
  const conflicts = []; let multi = 0; for (const [k, list] of byId) { const srcs = new Set(list.map((x) => x.src)); if (srcs.size < 2) continue; multi++; const ds = list.map((x) => Date.parse(x.published ?? '')).filter(Number.isFinite); if (ds.length > 1 && Math.max(...ds) - Math.min(...ds) > 86_400_000) conflicts.push({ identifier: k, sources: [...srcs], note: 'abweichende Veröffentlichungsdaten' }); }
  const llm = d.stages?.find((s) => s.stage === 'llm_context'); const kn = d.stages?.find((s) => s.stage === 'knowledge');
  const idTotal = (llm?.out?.identifiersInContext ?? 0) + (llm?.out?.identifiersMissing ?? 0);
  const mcpStage = d.stages?.find((s) => s.stage === 'mcp'); const persStage = d.stages?.find((s) => s.stage === 'persistence');
  const dryFailedStages = (d.stages ?? []).filter((s) => s.status === 'failed'); const dryFailed = dryFailedStages.map((s) => s.stage);
  const chainEvidence = dryFailedStages.flatMap((s) => (s.out?.rejectedItems?.length ? s.out.rejectedItems.map((x) => ({ stage: s.stage, src: x.src, rule: x.rule, field: 'enrichment', measured: s.out.rejected, limit: 0, code: `${x.code}${x.reason ? ':' + x.reason : ''}`, ref: x.id })) : [{ stage: s.stage, field: null, measured: s.out?.rejected ?? s.errors?.length ?? null, limit: 0, code: s.errors?.[0] ?? 'stage_failed' }]));
  const chainWhy = dryFailedStages.length ? `Laufzeit: ${dryFailedStages.map((s) => `${s.stage} (${[...new Set((s.out?.rejectedItems ?? []).map((x) => `${x.code}${x.reason ? ':' + x.reason : ''}`)).values(), ...(s.out?.rejectedItems?.length ? [] : (s.errors ?? []).slice(0, 2))].join(', ') || 'fehlgeschlagen'})`).join('; ')}. Kein Datenqualitätsfehler einer Quelle.` : undefined;
  const comp = [
    { ...check({ id: 'chain_without_failed_stage', scope: 'component', value: d.code === 'ok' ? dryFailed.length === 0 : null, critical: true, evidence: chainEvidence, why: chainWhy }), ...(dryFailed.length ? { cause: 'runtime' } : {}) },
    check({ id: 'identifier_in_llm_context', scope: 'component', na: !idTotal && !!llm && llm.status === 'ok', why: idTotal ? undefined : 'keine Kennungen im Bestand: nichts in den Kontext zu übernehmen', value: idTotal ? rate(llm.out.identifiersInContext, idTotal) : null, threshold: prof.component.minIdentifierInContext, op: 'min', evidence: llm?.out ? [{ identifiers: idTotal, included: llm.out.identifiersInContext, missing: llm.out.identifiersMissing, readBackItems: llm.out.readBackItems, includedItems: llm.out.itemsInContext, omitted: llm.out.omitted, identifierIndex: llm.out.identifierIndex }] : [] }),
    (() => { // Deep Links: Nachweis nur durch tatsächlich abgerufene, gespeicherte und über MCP lesbare Dokumente (keine Aussage ohne Ausführung)
      const dl = d.stages?.find((s) => s.stage === 'deeplinks'); const o = dl?.out; const on = !!dl && dl.status !== 'skipped';
      if (!on) return check({ id: 'deeplink_documents', scope: 'component', na: true, value: null, why: dl?.na ?? 'Deep Links nicht geprüft (linkPolicy nicht aktiviert oder Stufe nicht ausgeführt)' });
      const rp = o?.replay; const fetched = o?.ok ?? 0; const persisted = rp ? rp.stored ?? 0 : null; const mcpOk = rp?.mcp?.status === 'ok';
      const value = dl.status === 'failed' || !fetched ? false : (rp == null ? null : persisted === fetched && mcpOk);
      return check({ id: 'deeplink_documents', scope: 'component', value, critical: true, evidence: [{ eligible: o?.eligible ?? 0, requested: o?.requested ?? 0, fetched, failed: o?.failed ?? 0, persisted, mcpRetrievable: rp ? mcpOk : null, skipped: o?.skipped ?? {}, byCode: o?.byCode ?? {} }], why: value === true ? `${fetched} Deep-Link-Dokument(e) abgerufen, ${persisted} gespeichert, über knowledge_get_document abrufbar` : value === null ? 'Dokumente abgerufen, aber Server-Replay (Speicherung/MCP) nicht belegt' : `Deep Links konfiguriert, aber kein belegtes Dokument: ${dl.errors.join(', ') || 'Replay fehlgeschlagen'}` });
    })(),
    ...docChecks(def, d.stages?.find((s) => s.stage === 'deeplinks')),
    ...factChecks(def, d.stages?.find((s) => s.stage === 'deeplinks')),
    ...expectationChecks(def, d.stages?.find((s) => s.stage === 'deeplinks')),
    ...runtimeChecks(def),
    check({ id: 'mcp_availability', scope: 'component', value: mcpStage?.status === 'ok' && (mcpStage.out?.checked ?? 0) > 0 ? (mcpStage.out.ok === mcpStage.out.checked) : mcpStage?.status === 'failed' ? false : null, critical: false, threshold: null, why: mcpStage?.status === 'ok' ? `knowledge_get_item über den echten MCP-Pfad: ${mcpStage.out?.ok}/${mcpStage.out?.checked} Datensätze abrufbar` : mcpStage?.status === 'simulated' ? 'MCP-Stufe nur simuliert (kein Server-Replay): nicht nachgewiesen' : 'MCP-Stufe nicht ausgeführt: nicht nachgewiesen', evidence: mcpStage?.out?.checked !== undefined ? [{ tool: mcpStage.out.tool, checked: mcpStage.out.checked, ok: mcpStage.out.ok }] : [] }),
    check({ id: 'server_replay_consistent', scope: 'component', value: persStage?.status === 'simulated' || !persStage?.out ? null : persStage.out.rejected === 0 && persStage.out.stored === (d.records ?? 0), evidence: persStage?.out ? [{ stored: persStage.out.stored, rejected: persStage.out.rejected, records: d.records ?? 0 }] : [], why: 'Server-Replay hat genau die Datensätze des Dry-Runs übernommen' }),
    check({ id: 'persistence_executed', scope: 'component', value: d.stages?.find((s) => s.stage === 'persistence')?.status === 'simulated' ? null : d.stages?.find((s) => s.stage === 'persistence')?.status === 'ok', critical: false }),
    check({ id: 'source_consistency', scope: 'component', na: !multi && recs.length > 0, value: multi ? rate(conflicts.length, multi) : null, threshold: prof.component.maxConflictRate, op: 'max', evidence: multi ? conflicts : [{ comparableIdentifiers: 0, records: recs.length }], why: multi ? `${multi} Kennungen in mehreren Quellen verglichen, ${conflicts.length} Abweichungen` : 'keine Kennung kommt in mehreren Quellen vor: es gibt nichts zu vergleichen' }),
    check({ id: 'requests_within_budget', scope: 'component', why: 'externe Requests (Fixture-Zugriffe zählen nicht)', value: d.usage ? (d.usage.externalRequests ?? d.usage.requests) : null, threshold: prof.component.maxRequests, op: 'max' }),
    check({ id: 'context_tokens', scope: 'component', value: llm?.out?.tokensEst ?? null, threshold: prof.component.maxContextTokens, op: 'max' }),
    check({ id: 'knowledge_items', scope: 'component', value: kn?.out?.items ?? null, threshold: 1, op: 'min' }),
    ...securityChecks(def),
  ];
  const criticalFail = [...sources.flatMap((s) => s.checks), ...comp].filter((c) => c.critical && c.verdict === 'fail').map((c) => `${c.scope}:${c.id}`);
  const all = [...sources.map((s) => ({ verdict: s.verdict })), ...rules.map((r) => ({ verdict: r.verdict })), ...comp];
  const verdict = criticalFail.length ? 'fail' : worst(all);
  const unknown = [...sources.flatMap((s) => s.checks), ...rules.flatMap((r) => r.checks), ...comp].filter((c) => c.verdict === 'unknown').map((c) => `${c.scope}:${c.id}`);
  const cost = { estimated: null, measured: { requests: d.usage?.externalRequests ?? d.usage?.requests ?? null, fixtureHits: d.usage?.fixtureHits ?? null, cacheHits: d.usage?.cacheHits ?? null, bytes: d.usage?.bytes ?? null, ms: (d.stages ?? []).reduce((a, s) => a + (s.ms ?? 0), 0) }, note: 'Geldkosten unbekannt (keine Modellaufrufe im Dry-Run); nicht als 0 gewertet.' };
  return { profile: prof.id, thresholds: { freshness: prof.freshness, source: prof.source, rule: prof.rule, component: prof.component }, verdict, blocking: criticalFail, unknown, sources, rules, component: { verdict: worst(comp), checks: comp }, cost, summary: { sources: sources.length, rules: rules.length, checks: sources.reduce((a, s) => a + s.checks.length, 0) + rules.reduce((a, r) => a + r.checks.length, 0) + comp.length, failed: [...sources.flatMap((s) => s.checks), ...rules.flatMap((r) => r.checks), ...comp].filter((c) => c.verdict === 'fail').length, warned: [...sources.flatMap((s) => s.checks), ...rules.flatMap((r) => r.checks), ...comp].filter((c) => c.verdict === 'warn').length } };
}

export const MAX_FINDINGS = 500;
const allChecks = (rep) => [...rep.sources.flatMap((s) => s.checks), ...rep.rules.flatMap((r) => r.checks), ...rep.component.checks];

/** Findings-Form für EngineeringStore::saveReport: vollständig (bis MAX_FINDINGS), schlechteste zuerst, mit Messwert, Grenzwert, Vergleich und konkreten Belegen. */
export function toFindings(rep) {
  return allChecks(rep).sort((a, b) => RANK[b.verdict] - RANK[a.verdict]).slice(0, MAX_FINDINGS).map((c) => ({
    id: `${c.scope}:${c.id}`, verdict: c.verdict, scope: c.scope, ...(c.severity ? { severity: c.severity } : {}), ...(c.critical ? { critical: c.critical && c.verdict === 'fail' } : {}),
    ...(c.value !== undefined && c.value !== null ? { value: c.value } : {}), ...(c.threshold !== undefined && c.threshold !== null ? { threshold: c.threshold } : {}), ...(c.op ? { op: c.op } : {}),
    ...((c.why || c.cause) ? { detail: `${c.cause ? `[${c.cause}] ` : ''}${c.why ?? ''}`.trim().slice(0, 300) } : {}),
    ...(c.evidence?.length ? { evidence: c.evidence.slice(0, 3).map((e) => ({ ...(c.verdict !== 'pass' && c.scope !== 'component' ? { check: c.id, stage: STAGE_OF[c.id] ?? null, field: c.field ?? FIELD_OF[c.id] ?? null, measured: c.value ?? null, limit: c.threshold ?? null } : {}), ...e })) } : {}) }));
}

/** Gesamtzahl und Abschneidung, damit Berichte nie still unvollständig sind. */
export function findingStats(rep) {
  const rows = allChecks(rep); const by = { pass: 0, fail: 0, warn: 0, unknown: 0, not_applicable: 0 }; for (const c of rows) by[c.verdict]++;
  return { findingsTotal: rows.length, findingsSent: Math.min(rows.length, MAX_FINDINGS), findingsTruncated: rows.length > MAX_FINDINGS, byVerdict: by };
}
