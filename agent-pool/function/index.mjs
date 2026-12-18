// Azure-Functions-Variante (Node v4-Programmiermodell): HTTP-Trigger /mcp und Timer zur Recherche-Aktualisierung.
// Hinweis: Als Funktions-Paket muss runner/src mit ausgeliefert werden (siehe agent-pool/README.md).
import { app as fn } from '@azure/functions';
import { createApp } from '../src/app.mjs';

let a; const get = () => (a ??= createApp());
fn.http('mcp', { methods: ['POST', 'GET'], authLevel: 'anonymous', route: '{*all}', handler: async (req) => {
  const r = await get().handle({ method: req.method, path: new URL(req.url).pathname.replace(/^\/api/, ''), authorization: req.headers.get('authorization'), body: await req.text() });
  return { status: r.status, jsonBody: r.body, headers: { 'cache-control': 'no-store' } };
} });
fn.timer('refresh', { schedule: '0 */15 * * * *', handler: async () => { const x = get(); const c = await x.getConfig(); if (c.kind === 'research') await x.agent.ensureFresh(); } });
