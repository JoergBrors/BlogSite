// Minimaler MCP-Client (JSON-RPC 2.0): stdio und Streamable HTTP. Nur initialize, tools/list, tools/call.
import { spawn } from 'node:child_process';
import { safeFetch } from './ssrf.mjs';

const PROTOCOL = '2025-03-26';
const rpc = (id, method, params) => ({ jsonrpc: '2.0', id, method, params });

export class StdioClient {
  constructor({ command, args = [], cwd, env = {} }) { this.cfg = { command, args, cwd, env }; this.n = 0; this.pending = new Map(); this.buf = ''; }
  async start() {
    // Minimale Umgebung: Provider-Schlüssel und Agent-Daten werden nie an Tool-Prozesse weitergereicht.
    const env = { PATH: process.env.PATH, HOME: '/tmp', ...this.cfg.env };
    this.p = spawn(this.cfg.command, this.cfg.args, { cwd: this.cfg.cwd, env, stdio: ['pipe', 'pipe', 'ignore'] });
    this.p.on('error', (e) => this.#failAll(e));
    this.p.on('exit', () => this.#failAll(new Error('MCP-Prozess beendet')));
    this.p.stdout.on('data', (d) => {
      this.buf += d; let i;
      while ((i = this.buf.indexOf('\n')) >= 0) {
        const line = this.buf.slice(0, i).trim(); this.buf = this.buf.slice(i + 1);
        if (!line) continue; let m; try { m = JSON.parse(line); } catch { continue; }
        const w = this.pending.get(m.id); if (w) { this.pending.delete(m.id); m.error ? w.rej(new Error(String(m.error.message ?? 'MCP-Fehler').slice(0, 200))) : w.res(m.result); }
      }
      if (this.buf.length > 5_000_000) this.p.kill();
    });
    await this.request('initialize', { protocolVersion: PROTOCOL, capabilities: {}, clientInfo: { name: 'blogsite-agent', version: '0.1.2' } });
    this.p.stdin.write(JSON.stringify({ jsonrpc: '2.0', method: 'notifications/initialized' }) + '\n');
  }
  #failAll(e) { for (const w of this.pending.values()) w.rej(e); this.pending.clear(); }
  request(method, params, timeoutMs = 15000) {
    const id = ++this.n;
    return new Promise((res, rej) => {
      const t = setTimeout(() => { this.pending.delete(id); rej(new Error('Zeitüberschreitung')); }, timeoutMs);
      this.pending.set(id, { res: (v) => { clearTimeout(t); res(v); }, rej: (e) => { clearTimeout(t); rej(e); } });
      this.p.stdin.write(JSON.stringify(rpc(id, method, params)) + '\n');
    });
  }
  close() { try { this.p?.kill(); } catch { /* bereits beendet */ } }
}

export class HttpClient {
  constructor({ url, allowHosts, resolve, fetchImpl, allowHttp, localAllow, bearer }) { this.cfg = { url, allowHosts, resolve, fetchImpl, allowHttp, localAllow }; this.bearer = bearer; this.n = 0; }
  async start() { await this.request('initialize', { protocolVersion: PROTOCOL, capabilities: {}, clientInfo: { name: 'blogsite-agent', version: '0.1.2' } }); }
  async request(method, params, timeoutMs = 15000) {
    const tok = this.bearer ? await this.bearer() : null; // OAuth-/Bearer-Token nur lokal, nur im Header
    const r = await safeFetch(this.cfg.url, { ...this.cfg, timeoutMs, method: 'POST', headers: { ...(tok ? { authorization: `Bearer ${tok}` } : {}), 'content-type': 'application/json', accept: 'application/json, text/event-stream', ...(this.sid ? { 'mcp-session-id': this.sid } : {}) }, body: JSON.stringify(rpc(++this.n, method, params)) });
    this.sid ??= r.headers?.get?.('mcp-session-id') ?? undefined;
    if (r.status === 401) throw Object.assign(new Error('MCP-Server verlangt Anmeldung (OAuth)'), { code: 'auth_required' });
    if (r.status >= 400) throw new Error(`MCP-Server antwortet mit ${r.status}`);
    let m; const ct = r.headers?.get?.('content-type') ?? '';
    if (ct.includes('text/event-stream')) { for (const l of r.text.split('\n')) if (l.startsWith('data:')) { try { const x = JSON.parse(l.slice(5)); if (x.id === this.n) m = x; } catch { /* ignorieren */ } } }
    else { try { m = JSON.parse(r.text); } catch { throw new Error('Ungültige MCP-Antwort'); } }
    if (!m) throw new Error('Keine MCP-Antwort');
    if (m.error) throw new Error(String(m.error.message ?? 'MCP-Fehler').slice(0, 200));
    return m.result;
  }
  close() {}
}
