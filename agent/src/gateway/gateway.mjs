// MCP-Gateway (ADR-CONNECT-005): Erkennung, freigabepflichtiger Aufruf mit Limits, Audit ohne Inhalte.
// Tool-Ergebnisse sind untrusted Daten: begrenzt, als solche markiert, nie als Anweisung weitergereicht.
import { createHash } from 'node:crypto';
import { appendFileSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { Registry } from './registry.mjs';
import { HttpClient, StdioClient } from './mcp-client.mjs';

export class Gateway {
  /** servers: [{id, type:'stdio', command, args} | {id, type:'http', url}] aus der lokalen Datei mcp.json (nie vom Server). */
  constructor({ dir, servers = [], allowHosts = [], localAllow = [], resolve, fetchImpl, clientFactory, audit } = {}) {
    this.dir = dir; this.servers = new Map(servers.map((s) => [s.id, s])); this.registry = new Registry(dir);
    this.opts = { allowHosts, localAllow, resolve, fetchImpl }; this.factory = clientFactory ?? ((s) => s.type === 'stdio' ? new StdioClient(s) : new HttpClient({ url: s.url, ...this.opts }));
    this.auditFile = join(dir, 'mcp-audit.jsonl'); this.auditFn = audit;
  }
  static fromDir(dir, extra = {}) {
    let cfg = {}; try { cfg = JSON.parse(readFileSync(join(dir, 'mcp.json'), 'utf8')); } catch { /* keine Konfiguration */ }
    const servers = (cfg.servers ?? []).filter((s) => /^[a-z0-9_-]{1,40}$/.test(s?.id ?? '') && (s.type === 'stdio' ? typeof s.command === 'string' : s.type === 'http' && typeof s.url === 'string'));
    return new Gateway({ dir, servers, allowHosts: cfg.allowHosts ?? [], localAllow: Array.isArray(cfg.localAllow) ? cfg.localAllow.filter((x) => /^[A-Za-z0-9.\-\[\]:]{1,80}:\d{1,5}$/.test(String(x))) : [], ...extra });
  }
  #audit(e) { const l = { t: new Date().toISOString(), ...e }; try { appendFileSync(this.auditFile, JSON.stringify(l) + '\n', { mode: 0o600 }); } catch { /* Audit darf den Betrieb nicht stoppen */ } this.auditFn?.(l); }
  async #with(serverId, fn) {
    const s = this.servers.get(serverId); if (!s) throw new Error('MCP-Server nicht konfiguriert');
    const c = this.factory(s); await c.start();
    try { return await fn(c); } finally { c.close(); }
  }
  async discover(serverId) {
    const s = this.servers.get(serverId);
    const tools = await this.#with(serverId, async (c) => {
      const all = []; let cursor;
      for (let page = 0; page < 20; page++) { // Pagination (nextCursor); harte Obergrenze gegen Endlosschleifen
        const r = await c.request('tools/list', cursor ? { cursor } : {});
        all.push(...(Array.isArray(r?.tools) ? r.tools : []));
        cursor = typeof r?.nextCursor === 'string' && r.nextCursor ? r.nextCursor : undefined;
        if (!cursor || all.length >= 500) break;
      }
      return all.slice(0, 500);
    });
    const out = this.registry.discover(serverId, tools, `${serverId}|${s?.type}|${s?.url ?? s?.command ?? ''}`);
    this.#audit({ ev: 'discover', server: serverId, ...out }); return out;
  }
  async call(key, args = {}) {
    const t = this.registry.get(key); const argHash = createHash('sha256').update(JSON.stringify(args ?? {})).digest('hex').slice(0, 16);
    const deny = (why) => { this.#audit({ ev: 'call', tool: key, argHash, result: 'denied', why }); throw new Error('Tool-Aufruf nicht erlaubt: ' + why); };
    if (!t) deny('unbekannt'); if (t.status !== 'approved') deny('nicht freigegeben (' + t.status + ')');
    if (JSON.stringify(args ?? {}).length > 20000) deny('Argumente zu groß');
    if (!this.registry.consume(key)) deny('Aufrufbudget erschöpft');
    const started = Date.now();
    try {
      const r = await this.#with(t.server, (c) => c.request('tools/call', { name: t.name, arguments: args ?? {} }, t.limits.timeoutMs));
      let text = (Array.isArray(r?.content) ? r.content.map((x) => (x?.type === 'text' ? String(x.text) : `[${x?.type ?? 'unbekannt'} ausgelassen]`)).join('\n') : '');
      const bytes = Buffer.byteLength(text); const truncated = bytes > t.limits.maxBytes;
      if (truncated) text = Buffer.from(text).subarray(0, t.limits.maxBytes).toString('utf8');
      this.#audit({ ev: 'call', tool: key, argHash, result: r?.isError ? 'tool-error' : 'ok', ms: Date.now() - started, bytes, truncated });
      return { untrusted: true, source: key, scope: t.limits.scope, truncated, isError: !!r?.isError, text };
    } catch (e) { this.#audit({ ev: 'call', tool: key, argHash, result: 'error', ms: Date.now() - started }); throw new Error('Tool-Aufruf fehlgeschlagen: ' + String(e.message).slice(0, 120)); }
  }
}
