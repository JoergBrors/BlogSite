// BlogSite Agent – Einstieg (ADR-CONNECT-004, ADR-AGENT-003). Profile: connect | worker | research | all-in-one.
import { pickPort } from './port.mjs';
import { readFileSync } from 'node:fs';
import { mock } from '../../runner/src/adapters/mock.mjs';
import { direct } from '../../runner/src/adapters/direct.mjs';
import { anthropic } from '../../runner/src/adapters/anthropic.mjs';
import { openai } from '../../runner/src/adapters/openai.mjs';
import { google } from '../../runner/src/adapters/google.mjs';
import { azure } from '../../runner/src/adapters/azure.mjs';
import { Connection } from './connect.mjs';
import { Store } from './store.mjs';
import { createUi } from './ui.mjs';
import { Gateway } from './gateway/gateway.mjs';
import { createRuntime } from './runtime.mjs';
import { LocalAuth, Audit } from './auth.mjs';
import { Logger } from './logger.mjs';

const PROFILES = { connect: { worker: false }, worker: { worker: true }, research: { worker: true }, crawler: { worker: false, crawler: true }, mcp: { worker: false, mcp: true }, 'all-in-one': { worker: true, mcp: true } };
const version = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8')).version;
const log = (m) => console.log(`[agent] ${m}`);
const profile = process.env.AGENT_PROFILE ?? 'connect';
if (!(profile in PROFILES)) { console.error(`Profil "${profile}" ist in dieser Version nicht verfügbar (erlaubt: ${Object.keys(PROFILES).join(', ')}).`); process.exit(2); }

const store = new Store(process.env.AGENT_DATA_DIR ?? '/data');
const conn = new Connection({ store, log });
const wantedPort = Number(process.env.AGENT_UI_PORT ?? 8787);
if (!Number.isInteger(wantedPort) || wantedPort < 1 || wantedPort > 65535) { console.error('AGENT_UI_PORT muss eine Zahl von 1 bis 65535 sein.'); process.exit(2); }
// Installationspakete setzen AGENT_UI_PORT_SEARCH: ist der Port belegt, wird der nächste freie genommen (steht in der Einrichtungs-Adresse im Protokoll)
const port = Number(process.env.AGENT_UI_PORT_SEARCH ?? 0) > 0 ? (await pickPort(wantedPort, { search: Number(process.env.AGENT_UI_PORT_SEARCH), bind: process.env.AGENT_UI_BIND ?? '127.0.0.1' })) ?? wantedPort : wantedPort;
if (port !== wantedPort) log(`Port ${wantedPort} ist belegt, die Oberfläche verwendet Port ${port}.`);
export const agentName = String(process.env.AGENT_NAME ?? '').replace(/[^\p{L}\p{N} ._-]/gu, '').slice(0, 60); // Anzeigename dieser Installation (nur Anzeige)
const gateway = PROFILES[profile].mcp ? Gateway.fromDir(store.dir) : null;
const adapters = { mock, direct, anthropic: anthropic(), openai: openai(), google: google(), 'azure-foundry': azure() }; // Provider-Zugangsdaten nur aus der Umgebung, nie aus Konfiguration oder Server
const logger = Logger.fromEnv(process.env, store.dir); // AGENT_LOG=off|info|debug (Standard aus), AGENT_LOG_DIR, AGENT_LOG_KEEP_DAYS (höchstens 3), AGENT_LOG_MAX_MB
if (logger.on) log(`Betriebsprotokoll aktiv (${logger.level}), Ordner ${logger.dir}, höchstens ${logger.keepDays} Tage`);
const runtime = createRuntime({ logger, dir: store.dir, conn, profile, worker: PROFILES[profile].worker, version, gateway, adapters, log });
const auth = new LocalAuth({ store, conn, db: runtime.db, central: runtime.central, audit: new Audit(runtime.db), port: Number(process.env.AGENT_PUBLIC_PORT ?? port) });
const ui = createUi({ auth, conn, gateway, definitions: runtime.repo, runtime, profile, version, port, bind: process.env.AGENT_UI_BIND ?? '127.0.0.1', log });
try { await ui.listen(); } catch (e) {
  if (e?.code === 'EADDRINUSE') { console.error(`Port ${port} ist bereits belegt. Setze AGENT_UI_PORT auf einen freien Port (z. B. 8788) und starte den Agenten neu.`); process.exit(3); }
  throw e;
}
log(`BlogSite Agent ${version}, Profil ${profile}${agentName ? ', Name ' + agentName : ''}`);
log(`Einrichtung: http://127.0.0.1:${port}/?t=${ui.startToken}`);
runtime.start();

let stopping = false;
const shutdown = async (sig) => {
  if (stopping) return;
  stopping = true; log(`${sig}: beende kontrolliert`);
  await runtime.stop(20000); // laufender Lauf: sonst wird er beim nächsten Start als „unterbrochen“ wiederholt
  await ui.close().catch(() => {});
  process.exit(0);
};
process.on('SIGTERM', () => shutdown('SIGTERM'));
process.on('SIGINT', () => shutdown('SIGINT'));
