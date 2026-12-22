// Zentrale Konfiguration (ADR-PLATFORM-003/004/009): Desired-Paket von BlogSite prüfen, atomar anwenden, Rollback bei Fehler.
// Vertrauen: Kanal (Zertifikat) + Prüfsumme + monotone Version + Bindung an die Verbindung. Sicherheitskritische Werte (Provider-Endpunkte,
// Quellenhosts, nicht freigegebene Tools) wendet der Agent nur an, wenn sie lokal freigegeben sind. Secrets kommen nie aus dem Paket.
import { createHash } from 'node:crypto';
import { existsSync, readFileSync } from 'node:fs';
import { validateDefinition } from './definition.mjs';

const KEY = /^[a-z0-9][a-z0-9-]{1,26}$/;
const MAX_WORKLOADS = 50;
const hostOf = (u) => { try { const x = new URL(u); return x.protocol === 'https:' ? x.hostname.toLowerCase() : null; } catch { return null; } };
/** Übernahme einer unveränderten lokalen Definition in die zentrale Verwaltung (ADR-PLATFORM-002): nur bei inhaltlicher Gleichheit. */
const canon = (v) => JSON.stringify(v, (_, x) => (x && typeof x === 'object' && !Array.isArray(x) ? Object.fromEntries(Object.entries(x).sort(([a], [b]) => (a < b ? -1 : 1))) : x));
const sameDef = (a, b) => !!a && !!b && canon(a) === canon(b);
const fail = (code, detail) => Object.assign(new Error(detail ?? code), { code });

/**
 * Auflösung einer Secret-Referenz (eindeutig, Groß-/Kleinschreibung wie unter Linux):
 *  - Referenz im Format ^[A-Z][A-Z0-9_]{2,63}$ (z. B. GOOGLE_API_KEY): die Umgebungsvariable mit genau diesem Namen;
 *  - jede Referenz zusätzlich als BLOGSITE_SECRET_<REF> (Altschema, Bindestriche werden zu Unterstrichen);
 *  - Docker-/Datei-Secret /run/secrets/<ref>.
 * Es wird nie die gesamte Umgebung gelesen oder gemeldet.
 */
export const ENV_STYLE_REF = /^[A-Z][A-Z0-9_]{2,63}$/;
const secretEnv = (ref, env) => (ENV_STYLE_REF.test(ref) && env[ref]) || env[`BLOGSITE_SECRET_${ref.toUpperCase().replace(/-/g, '_')}`] || '';
const secretFile = (ref) => (/^[A-Za-z0-9][A-Za-z0-9_-]{1,63}$/.test(ref) ? `/run/secrets/${ref}` : null);

/** Secret-Vorhandensein (nur boolesch). */
export const defaultSecretPresent = (ref, env = process.env, exists = existsSync) => !!secretEnv(ref, env) || (!!secretFile(ref) && exists(secretFile(ref)));

/** Secret-Wert nur für den Adapteraufruf (nie loggen, nie anzeigen, nie melden). */
export const defaultSecretValue = (ref, env = process.env) => {
  const v = secretEnv(ref, env);
  if (v) return v;
  const file = secretFile(ref);
  if (!file) return null;
  try { return readFileSync(file, 'utf8').trim() || null; } catch { return null; }
};

export class Central {
  constructor({ db, repo, registry = () => null, connectionId = () => null, adapters = [], secretPresent = defaultSecretPresent, secretValue = defaultSecretValue, now = Date.now, log = () => {} }) {
    Object.assign(this, { db, repo, registry, connectionId, adapters, secretPresent, secretValue, now, log });
  }

  state() {
    const r = this.db.get('SELECT * FROM central_state WHERE id = 1'), pend = r.pending ? JSON.parse(r.pending).pkg : null;
    return { appliedVersion: r.applied_version, checksum: r.checksum, state: r.state, error: r.error, detail: r.detail, pendingVersion: r.pending_version, gaps: r.pending ? this.#gaps(JSON.parse(r.pending).pkg) : [], providers: pend?.providers ?? JSON.parse(r.providers), users: JSON.parse(r.users), mcp: pend?.mcp ?? JSON.parse(r.mcp ?? '[]') }; // wartendes Paket: Anzeige für die lokale Entscheidung
  }
  #set(f) { const keys = Object.keys(f); this.db.run(`UPDATE central_state SET ${keys.map((k) => `${k} = ?`).join(', ')}, updated_ms = ? WHERE id = 1`, ...keys.map((k) => f[k]), this.now()); }

  /** Azure-Queue-Konfiguration der Verarbeitungsgruppe (Konto, Queue, Tenant, Client-ID – keine Secrets) oder null. */
  azureConfig() { try { return JSON.parse(this.db.get('SELECT azure FROM central_state WHERE id = 1').azure); } catch { return null; } }

  /** Letzte erfolgreiche Synchronisation (Aktualität der Benutzerliste, ADR-PLATFORM-006). */
  touchSynced() { this.db.run("INSERT OR REPLACE INTO meta (key, value) VALUES ('users_ok_ms', ?)", String(this.now())); }

  /** Lokale Freigabe eines kritischen Wertes; wendet ein wartendes Paket an, sobald nichts mehr fehlt. */
  approve(kind, value) {
    if (!['endpoint', 'source', 'recipient'].includes(kind) || typeof value !== 'string' || !value) throw new Error('Freigabeart ungültig');
    this.db.run('INSERT OR IGNORE INTO trust_allow (kind, value, created_ms) VALUES (?,?,?)', kind, value.toLowerCase(), this.now());
    return this.retryPending();
  }
  revoke(kind, value) { this.db.run('DELETE FROM trust_allow WHERE kind = ? AND value = ?', kind, String(value).toLowerCase()); }
  trusted() { return this.db.all('SELECT kind, value FROM trust_allow ORDER BY kind, value'); }
  retryPending() {
    const r = this.db.get('SELECT pending FROM central_state WHERE id = 1');
    if (!r?.pending) return { ok: true, state: this.state().state };
    const p = JSON.parse(r.pending);
    return this.handle({ version: p.version, checksum: p.checksum, package: p.text });
  }

  #gaps(pkg) {
    const allow = new Set(this.db.all('SELECT kind, value FROM trust_allow').map((x) => `${x.kind}|${x.value}`)), reg = this.registry(), gaps = [], seen = new Set();
    const add = (kind, value, workload) => { const k = `${kind}|${value}`; if (allow.has(k) || seen.has(k)) return; seen.add(k); gaps.push({ kind, value, workload }); };
    for (const p of pkg.providers ?? []) for (const e of p.endpoints ?? []) add('endpoint', hostOf(e) ?? String(e).toLowerCase(), null);
    for (const w of pkg.workloads) {
      for (const s of w.definition.sources ?? []) { const h = hostOf(s); if (h) add('source', h, w.key); }
      for (const r of w.definition.recipients ?? []) add('recipient', String(r), w.key); // öffentliche age-Schlüssel: lokal bestätigen, bevor Ergebnisse dafür verschlüsselt werden
      for (const t of w.definition.tools ?? []) if (reg && reg.get(t)?.status !== 'approved') add('tool', t, w.key); // Freigabe: lokale MCP-Verwaltung
    }
    return gaps;
  }

  /** @param {{version:number, checksum:string, package:string}} d @returns {{ok:boolean, state:string, error?:string}} */
  handle(d) {
    const st = this.db.get('SELECT * FROM central_state WHERE id = 1');
    try {
      if (!d || typeof d.package !== 'string' || !Number.isInteger(d.version) || typeof d.checksum !== 'string') throw fail('schema');
      if (createHash('sha256').update(d.package).digest('hex') !== d.checksum) throw fail('checksum');
      let pkg; try { pkg = JSON.parse(d.package); } catch { throw fail('schema'); }
      if (pkg?.schema !== 1 || !Array.isArray(pkg.workloads) || pkg.workloads.length > MAX_WORKLOADS) throw fail('schema');
      const mine = this.connectionId();
      if (mine != null && String(pkg.connection) !== String(mine)) throw fail('wrong_connection');
      if (d.version < st.applied_version || (d.version === st.applied_version && st.checksum && st.checksum !== d.checksum)) throw fail('downgrade');
      if (d.version === st.applied_version && st.checksum === d.checksum) { if (st.state !== 'synced') this.#set({ state: 'synced', error: null, detail: null }); return { ok: true, state: 'synced' }; }
      const seen = new Set();
      for (const w of pkg.workloads) {
        if (!KEY.test(w?.key ?? '') || seen.has(w.key) || !Number.isInteger(w.epoch) || !Number.isInteger(w.version)) throw fail('invalid', `Workload-Kennung ungültig: ${String(w?.key).slice(0, 30)}`);
        seen.add(w.key);
        const v = validateDefinition(w.definition); if (!v.ok) throw fail('invalid', `${w.key}: ${v.errors.join('; ').slice(0, 200)}`);
        w.definition = v.def;
        if (this.repo.origin(w.key) === 'local' && !sameDef(this.repo.getDef(w.key), w.definition)) throw fail('local_conflict', `${w.key}: lokal vorhanden, nicht zentral verwaltet`);
      }
      const gaps = this.#gaps(pkg);
      if (gaps.length) { this.#set({ state: 'pending_approval', error: null, detail: null, pending: JSON.stringify({ version: d.version, checksum: d.checksum, text: d.package, pkg }), pending_version: d.version, users: JSON.stringify(Array.isArray(pkg.users) ? pkg.users : []) }); this.log(`zentrale Konfiguration v${d.version} wartet auf lokale Freigabe (${gaps.length})`); return { ok: false, state: 'pending_approval' }; }
      this.db.tx(() => {
        const keep = new Set();
        for (const w of pkg.workloads) { this.repo.saveCentral(w.key, w.definition, { epoch: w.epoch, version: w.version, enabled: w.enabled !== false }); keep.add(w.key); }
        for (const a of this.db.all("SELECT key FROM agents WHERE origin = 'central'")) if (!keep.has(a.key)) this.db.run('UPDATE agents SET retiring = 1, paused = 1 WHERE key = ?', a.key);
        this.#set({ applied_version: d.version, checksum: d.checksum, state: 'synced', error: null, detail: null, pending: null, pending_version: null, providers: JSON.stringify(pkg.providers ?? []), azure: JSON.stringify(pkg.azure ?? null), users: JSON.stringify(pkg.users ?? []), mcp: JSON.stringify(pkg.mcp ?? []) });
      });
      this.sweep();
      return { ok: true, state: 'synced' };
    } catch (e) { // Rollback ist schon erfolgt (tx); die zuletzt gültige Konfiguration bleibt aktiv
      const code = /^[a-z0-9_.:-]{1,40}$/.test(e.code ?? '') ? e.code : 'apply_failed';
      this.#set({ state: 'error', error: code, detail: String(e.message).slice(0, 300) }); const why = `${code}: ${String(e.message).slice(0, 200)}`; if (this.lastRejected !== why) { this.lastRejected = why; this.log(`zentrale Konfiguration abgelehnt (${why}) – die letzte gültige Version bleibt aktiv; Ursache in BlogSite korrigieren`); } // Grund nur einmal je Änderung loggen, nicht bei jedem Sync
      return { ok: false, state: 'error', error: code };
    }
  }

  /**
   * Auflösung für einen Lauf (ADR-PLATFORM-008): Profil aus dem angewendeten Paket, Schlüssel aus der lokalen Quelle. Ein Workload sieht nur das Secret
   * seines eigenen Profils. @returns {{credentials?:{key?:string,endpoint?:string}, model?:string, maxCostEur?:number}} @throws Error mit code
   */
  resolveProfile(def) {
    if (!def.provider_profile) return {};
    const p = this.state().providers.find((x) => x.name === def.provider_profile);
    if (!p || p.provider !== def.provider) throw fail('profile_missing');
    const allow = new Set(this.db.all("SELECT value FROM trust_allow WHERE kind = 'endpoint'").map((x) => x.value));
    for (const e of p.endpoints ?? []) if (!allow.has(hostOf(e))) throw fail('endpoint_untrusted'); // lokale Freigabe fehlt
    let key;
    if (p.secret_ref) { key = this.secretValue(p.secret_ref); if (!key) throw fail('secret_missing'); }
    return { credentials: { ...(key ? { key } : {}), ...(p.endpoints?.[0] ? { endpoint: p.endpoints[0] } : {}) }, model: p.model ?? undefined, maxCostEur: p.max_cost_eur ?? undefined };
  }

  /** Entfernte zentrale Workloads werden erst nach laufendem Lauf und abgelieferten Ergebnissen freigegeben (Übergabe ohne Doppelausführung). */
  sweep() {
    const rel = JSON.parse(this.db.get('SELECT released FROM central_state WHERE id = 1').released);
    for (const a of this.db.all('SELECT key, central_epoch AS epoch FROM agents WHERE retiring = 1')) {
      const busy = this.db.get("SELECT COUNT(*) AS n FROM runs WHERE agent_key = ? AND state = 'running'", a.key).n + this.db.get("SELECT COUNT(*) AS n FROM outbox WHERE agent_key = ? AND state = 'pending'", a.key).n;
      if (busy) continue;
      this.db.tx(() => { this.db.run('DELETE FROM agents WHERE key = ?', a.key); rel.push({ key: a.key, epoch: a.epoch ?? 0 }); this.#set({ released: JSON.stringify(rel) }); });
    }
  }
  released() { return JSON.parse(this.db.get('SELECT released FROM central_state WHERE id = 1').released); }
  ackReleased(sent) { const left = this.released().filter((r) => !sent.some((s) => s.key === r.key && s.epoch === r.epoch)); this.#set({ released: JSON.stringify(left) }); }

  capabilities() {
    const secrets = {}; for (const p of this.state().providers) if (p.secret_ref) secrets[p.secret_ref] = !!this.secretPresent(p.secret_ref);
    return { adapters: this.adapters, max_workloads: MAX_WORKLOADS, secrets };
  }
  /** Teil des Sync-Bodys. */
  syncPart() {
    this.sweep(); const s = this.state();
    return { config: { applied_version: s.appliedVersion, ...(s.checksum ? { checksum: s.checksum } : {}), state: s.state === 'none' ? 'none' : s.state, ...(s.error ? { error: s.error } : {}) }, capabilities: this.capabilities(), released: this.released() };
  }
}
