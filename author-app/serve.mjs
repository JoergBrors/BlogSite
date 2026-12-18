// Lokaler statischer Server nur für Loopback. Kein Zugriff auf Dateien außerhalb von dist/.
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { extname, join, normalize, resolve } from 'node:path';
const root = resolve('dist'), port = Number(process.argv[2] || 8780);
const types = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css' };
createServer(async (req, res) => {
  const p = decodeURIComponent(new URL(req.url, 'http://x').pathname);
  const file = resolve(join(root, normalize(p === '/' ? '/index.html' : p)));
  const h = { 'Content-Security-Policy': "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; connect-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'", 'X-Content-Type-Options': 'nosniff', 'Referrer-Policy': 'no-referrer', 'Cache-Control': 'no-store' };
  if (!file.startsWith(root + '\\') && !file.startsWith(root + '/') && file !== root) { res.writeHead(403, h).end('403'); return; }
  try { const b = await readFile(file); res.writeHead(200, { ...h, 'Content-Type': types[extname(file)] || 'application/octet-stream' }).end(b); }
  catch { res.writeHead(404, h).end('404'); }
}).listen(port, '127.0.0.1', () => console.log(`Autoren-App: http://127.0.0.1:${port}`));
