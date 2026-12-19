// Aufruf: BLOGSITE_API_URL=https://… BLOGSITE_API_TOKEN=… node src/cli.mjs [tick|run]
// Das Token ist ein kurzlebiges Entra-Access-Token der Maschinenidentität (z. B. per Workload Identity Federation); es wird nie geloggt.
import { createApi, runOnce } from './runner.mjs';
import { mock } from './adapters/mock.mjs';
import { anthropic } from './adapters/anthropic.mjs';
import { openai } from './adapters/openai.mjs';
import { google } from './adapters/google.mjs';
import { azure } from './adapters/azure.mjs';

const { BLOGSITE_API_URL: url, BLOGSITE_API_TOKEN: token } = process.env;
if (!url || !token) { console.error('BLOGSITE_API_URL und BLOGSITE_API_TOKEN sind nötig.'); process.exit(2); }
const api = createApi({ baseUrl: url, token });
const adapters = { mock, anthropic: anthropic(), openai: openai(), google: google(), 'azure-foundry': azure() }; // Zugangsdaten nur aus der Runner-Umgebung (ANTHROPIC_API_KEY, OPENAI_API_KEY, GOOGLE_API_KEY, AZURE_AI_API_KEY/AZURE_AI_ENDPOINT), nie vom Server.
const mode = process.argv[2] ?? 'run';
const log = (m) => console.log(m);
if (mode === 'tick' || mode === 'run') { const t = await api('/api/agent/jobs/tick'); log(`tick -> ${t.status} created=${t.body?.created ?? '?'}`); }
if (mode === 'run') {
  for (let i = 0; i < 10; i++) { const r = await runOnce({ api, adapters, log }); log(`lauf ${i + 1}: ${r}`); if (r === 'idle') break; }
}
