// Web-App-Variante (Azure App Service / Container): node server.mjs. TLS terminiert die Plattform.
import { createServer } from 'node:http';
import { createApp } from './src/app.mjs';

const app = createApp();
createServer(async (req, res) => {
  const chunks = []; let size = 0;
  for await (const c of req) { size += c.length; if (size > 256 * 1024) { res.writeHead(413).end(); return; } chunks.push(c); }
  const r = await app.handle({ method: req.method, path: new URL(req.url, 'http://x').pathname, authorization: req.headers.authorization, body: Buffer.concat(chunks).toString() });
  res.writeHead(r.status, { 'content-type': 'application/json', 'cache-control': 'no-store', 'x-content-type-options': 'nosniff' });
  res.end(r.body ? JSON.stringify(r.body) : '');
}).listen(Number(process.env.PORT ?? 8080), () => console.log('agent-pool bereit'));

// Recherche nach Zeitplan aktualisieren (Web App läuft dauerhaft; bei Functions übernimmt das der Timer-Trigger).
if (process.env.POOL_REFRESH_TIMER !== '0') setInterval(() => app.getConfig().then((c) => c.kind === 'research' && app.agent.ensureFresh()).catch(() => console.error('refresh fehlgeschlagen')), 15 * 60_000).unref();
