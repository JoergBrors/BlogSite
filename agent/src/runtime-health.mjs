// Runtime Health Protocol V2 (ADR-CONNECT-021): Fähigkeiten und Komponentenzustand des Agents, rein deterministisch (keine KI, keine Provider-Aufrufe, keine Kosten).
// Serverantworten dienen nur der Anzeige und dem Sync-Takt; sie erweitern nie lokale Berechtigungen.
import { createHash } from 'node:crypto';
import { adapterSnapshot } from './adapters/snapshot.mjs';

export const PROTOCOL = 2;
export const STATES = ['ready', 'degraded', 'unavailable', 'unknown', 'not_applicable'];
export const HEARTBEAT_MS = 20_000;
export const HEALTH_INTERVAL_MS = 5 * 60_000;
export const MAX_BACKOFF_MS = 5 * 60_000;

/** Fähigkeiten aus den tatsächlich ausführbaren Befehlen und der Laufzeitkonfiguration (nicht aus dem Profilnamen). @param {string[]} commands @param {{worker?:boolean}} o */
export function deriveCapabilities(commands, { worker = false } = {}) {
  const set = new Set(commands);
  const caps = new Set(commands);
  if (worker && set.has('catalog.fetch')) { caps.add('catalog.parse'); caps.add('catalog.lookup'); caps.add('catalog.enrich'); }
  if (set.has('engineering.run')) { caps.add('engineering.execute'); caps.add('engineering.quality'); caps.add('catalog.dryrun'); caps.add('catalog.validate'); }
  return [...caps].filter((c) => /^[a-z_.]{2,30}$/.test(c)).sort().slice(0, 40);
}

/** Komponentenzustand. Nur prüfbare Angaben werden „ready“; Unbekanntes bleibt „unknown“ (ADR-AI-004). @param {{state:string, outbox:{pending:number,failed:number}, dbOk:boolean, worker:boolean, caps:string[], providerOk?:boolean|null, catalogBusy?:boolean}} i */
export function buildComponents({ state, outbox, dbOk, worker, caps, providerOk = null }) {
  const c = {};
  c.scheduler = state === 'running' ? 'ready' : state === 'outbox_full' || state === 'grant_expired' ? 'degraded' : 'unavailable';
  c.storage = dbOk ? 'ready' : 'unavailable';
  c.outbox = outbox.failed > 0 ? 'degraded' : outbox.pending > 500 ? 'degraded' : 'ready';
  c.connection = state === 'grant_expired' ? 'degraded' : 'ready';
  c.catalog = worker && caps.includes('catalog.fetch') ? 'ready' : 'not_applicable';
  c.engineering = caps.includes('engineering.run') ? 'ready' : 'unavailable';
  c.provider = providerOk === null ? 'unknown' : providerOk ? 'ready' : 'unavailable'; // letzter bekannter Zustand, nie ein eigener Aufruf
  c.html = worker ? 'unknown' : 'not_applicable';
  return c;
}

/** Stabile Revision (Delta-Übertragung): 16 Hex-Zeichen über die sortierten Komponenten. */
export function revision(components) {
  const sorted = Object.fromEntries(Object.keys(components).sort().map((k) => [k, components[k]]));
  return createHash('sha256').update(JSON.stringify({ components: sorted })).digest('hex').slice(0, 16);
}

/** Entscheidet, wann die Health-Matrix mitgesendet wird (bei Änderung oder alle 5 Minuten) und bestimmt das nächste Sync-Intervall. */
export class HealthReporter {
  constructor({ now = Date.now, random = Math.random } = {}) {
    Object.assign(this, { now, random });
    this.lastRev = null; this.lastSentMs = 0; this.serverRev = null; this.failures = 0; this.nextSyncSeconds = null; this.server = null; this.assessment = null; this.capsSent = null;
  }

  /** Teil des Sync-Bodys (V2-Felder). Alte Server ignorieren sie. */
  part(input) {
    const components = buildComponents(input);
    const rev = revision(components);
    const due = rev !== this.lastRev || this.now() - this.lastSentMs >= HEALTH_INTERVAL_MS || this.serverRev !== rev;
    const out = { protocol: PROTOCOL, build: input.build ?? undefined, time_utc: new Date(this.now()).toISOString(), health_rev: this.serverRev ?? undefined };
    const capsKey = input.caps.join(',');
    this.pendingCaps = undefined;
    if (this.capsSent !== capsKey) { out.capabilities = input.caps; this.pendingCaps = capsKey; }
    this.pendingRev = null;
    if (due) { out.health = { components }; this.pendingRev = rev; try { out.adapters = adapterSnapshot(); } catch { /* Adapter-Meldung ist optional */ } }
    this.current = { components, rev };
    return out;
  }

  /** Antwort des Servers übernehmen; nur Anzeige und Takt. */
  accept(body) {
    this.failures = 0;
    if (this.pendingRev) { this.lastRev = this.pendingRev; this.lastSentMs = this.now(); this.pendingRev = null; }
    if (this.pendingCaps !== undefined) { this.capsSent = this.pendingCaps; }
    const s = body?.server, a = body?.runtimeAssessment;
    this.server = s && typeof s === 'object' ? { protocolVersion: Number(s.protocolVersion) || null, status: ['operational', 'maintenance'].includes(s.status) ? s.status : 'unknown', maintenance: s.maintenance === true, timeUtc: typeof s.timeUtc === 'string' ? s.timeUtc.slice(0, 24) : null } : null;
    if (a && typeof a === 'object') {
      this.assessment = { eligible: a.eligible === true, ready: a.ready === true, reasonCodes: Array.isArray(a.reasonCodes) ? a.reasonCodes.filter((x) => typeof x === 'string' && /^[A-Z_]{3,30}$/.test(x)).slice(0, 12) : [], missingCapabilities: Array.isArray(a.missingCapabilities) ? a.missingCapabilities.filter((x) => typeof x === 'string').slice(0, 12) : [], recommendation: typeof a.recommendation === 'string' ? a.recommendation.slice(0, 600) : '' };
      this.serverRev = typeof a.healthRev === 'string' && /^[0-9a-f]{16}$/.test(a.healthRev) ? a.healthRev : null;
    }
    const n = Number(body?.polling?.nextSyncSeconds);
    this.nextSyncSeconds = Number.isFinite(n) ? Math.min(300, Math.max(10, Math.round(n))) : null; // Server darf das Intervall nur innerhalb fester Grenzen vorschlagen
  }

  /** Fehlschlag: exponentielles Backoff mit Jitter. */
  fail() { this.failures = Math.min(this.failures + 1, 8); }

  /** Nächstes Sync-Intervall in ms (Server-Empfehlung, sonst Vorgabe; bei Fehlern Backoff mit Jitter). */
  nextDelayMs(baseMs = HEARTBEAT_MS) {
    const base = this.nextSyncSeconds ? this.nextSyncSeconds * 1000 : baseMs;
    const back = this.failures > 0 ? Math.min(MAX_BACKOFF_MS, base * 2 ** this.failures) : base;
    return Math.round(back * (0.9 + this.random() * 0.2));
  }

  /** Lokale Sicht (lokales Agent-Cockpit): dieselbe Struktur wie im Server-Cockpit. */
  view() { return { protocol: PROTOCOL, components: this.current?.components ?? {}, rev: this.current?.rev ?? null, server: this.server, assessment: this.assessment, failures: this.failures, nextSyncSeconds: this.nextSyncSeconds }; }
}
