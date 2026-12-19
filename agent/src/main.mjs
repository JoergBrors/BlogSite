// BlogSite Agent – Einstieg (ADR-CONNECT-004). Profile: connect | worker | research | all-in-one.
import { readFileSync } from 'node:fs';
import { createApi, runOnce } from '../../runner/src/runner.mjs';
import { mock } from '../../runner/src/adapters/mock.mjs';
import { anthropic } from '../../runner/src/adapters/anthropic.mjs';
import { openai } from '../../runner/src/adapters/openai.mjs';
import { google } from '../../runner/src/adapters/google.mjs';
import { azure } from '../../runner/src/adapters/azure.mjs';
import { Connection } from './connect.mjs';
import { Store } from './store.mjs';
import { createUi } from './ui.mjs';
import { Gateway } from './gateway/gateway.mjs';
import { DefinitionStore } from './definitions.mjs';

const PROFILES = { connect: { worker: false }, worker: { worker: true }, research: { worker: true }, crawler: { worker: false, crawler: true }, mcp: { worker: false, mcp: true }, 'all-in-one': { worker: true, mcp: true } };
const version = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8')).version;
const log = (m) => console.log(`[agent] ${m}`);
const profile = process.env.AGENT_PROFILE ?? 'connect';
if (!(profile in PROFILES)) { console.error(`Profil "${profile}" ist in dieser Version nicht verfügbar (erlaubt: ${Object.keys(PROFILES).join(', ')}).`); process.exit(2); }

const store = new Store(process.env.AGENT_DATA_DIR ?? '/data');
const conn = new Connection({ store, log });
const port = Number(process.env.AGENT_UI_PORT ?? 8787);
const gateway = PROFILES[profile].mcp ? Gateway.fromDir(store.dir) : null;
const definitions = new DefinitionStore(store.dir);
const ui = createUi({ conn, gateway, definitions, profile, version, port, bind: process.env.AGENT_UI_BIND ?? '127.0.0.1', log, runtime: { agents: PROFILES[profile].worker ? 'mock' + (process.env.ANTHROPIC_API_KEY ? ', anthropic' : '') + (process.env.OPENAI_API_KEY ? ', openai' : '') : 'keine (nur Verbindung)' } });
await ui.listen();
log(`BlogSite Agent ${version}, Profil ${profile}`);
log(`Einrichtung: http://127.0.0.1:${port}/?t=${ui.startToken}`);

let stopping = false;
let current = Promise.resolve();
async function loop() {
  const adapters = { mock, anthropic: anthropic(), openai: openai(), google: google(), 'azure-foundry': azure() }; // Provider-Zugangsdaten nur aus der Umgebung, nie aus Konfiguration oder Server
  let delay = 5;
  while (!stopping) {
    if (conn.paired) {
      const c = await conn.check();
      if (c.ok && c.status === 'active' && PROFILES[profile].worker) {
        const api = createApi({ baseUrl: store.state().baseUrl, sign: conn.signer() });
        try {
          const r = await (current = runOnce({ api, adapters, log, tools: gateway ? { call: async (server, tool, args) => { const r = await gateway.call(`${server}/${tool}`, args); if (r.isError) throw Object.assign(new Error('Tool-Fehler'), { code: 'runner_error', retryable: false }); return r.text; } } : undefined }));
          delay = r === 'idle' ? 30 : 1;
        } catch (e) { log('Lauf fehlgeschlagen: ' + e.message); store.patchState({ lastError: 'Job-Lauf fehlgeschlagen' }); delay = 30; }
      } else delay = c.ok ? 30 : 60;
    } else delay = 5;
    for (let i = 0; i < delay * 2 && !stopping; i++) await new Promise((r) => setTimeout(r, 500));
  }
}
const done = loop();
const shutdown = async (sig) => {
  if (stopping) return;
  stopping = true; log(`${sig}: beende kontrolliert`);
  await Promise.race([Promise.allSettled([current, done]), new Promise((r) => setTimeout(r, 20000))]); // laufender Job: Lease verfällt notfalls, der Job wird wiederholt
  await ui.close().catch(() => {});
  process.exit(0);
};
process.on('SIGTERM', () => shutdown('SIGTERM'));
process.on('SIGINT', () => shutdown('SIGINT'));
