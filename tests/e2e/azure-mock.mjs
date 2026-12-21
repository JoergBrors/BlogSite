// Mock für Entra-Token-Endpunkt und Queue Storage REST (nur für Tests): prüft Client-Assertion (RS256, x5t#S256, Audience),
// Bearer-Token, Rollen (sender/processor), Sichtbarkeit, Pop-Receipts und DequeueCount. Kein Ersatz für echte RBAC-Tests.
import http from 'node:http';
import { createHash, createPublicKey, createVerify, randomBytes } from 'node:crypto';

export function startAzureMock({ tenant = 't1', registered = {}, now = () => Date.now() } = {}) {
  const queues = new Map(); const tokens = new Map(); const stats = { auth: 0, rejected: 0 };
  const q = (n) => { if (!queues.has(n)) queues.set(n, []); return queues.get(n); };
  const srv = http.createServer((req, res) => {
    const chunks = []; req.on('data', (c) => chunks.push(c));
    req.on('end', () => {
      const body = Buffer.concat(chunks).toString('utf8'); const u = new URL(req.url, 'http://x');
      const send = (s, b = '', h = {}) => { res.writeHead(s, h); res.end(b); };
      if (u.pathname === `/${tenant}/oauth2/v2.0/token`) {
        const f = new URLSearchParams(body); const [h, p, s] = String(f.get('client_assertion')).split('.');
        try {
          const head = JSON.parse(Buffer.from(h, 'base64url')), claims = JSON.parse(Buffer.from(p, 'base64url')); const reg = registered[claims.iss];
          if (!reg || head.alg !== 'RS256' || head['x5t#S256'] !== reg.x5t || claims.aud !== `http://${req.headers.host}${u.pathname}` || claims.exp < now() / 1000) throw new Error('bad');
          if (!createVerify('RSA-SHA256').update(`${h}.${p}`).verify(createPublicKey(reg.certPem), Buffer.from(s, 'base64url'))) throw new Error('sig');
          const t = randomBytes(12).toString('hex'); tokens.set(t, reg.role); stats.auth++;
          return send(200, JSON.stringify({ access_token: t, token_type: 'Bearer', expires_in: 3600 }), { 'content-type': 'application/json' });
        } catch { stats.rejected++; return send(401, '{"error":"invalid_client"}'); }
      }
      const role = tokens.get(String(req.headers.authorization ?? '').replace(/^Bearer /, ''));
      if (!role) return send(401);
      const m = /^\/([a-z0-9-]+)\/messages(?:\/([^/]+))?$/.exec(u.pathname);
      if (!m) { const mm = /^\/([a-z0-9-]+)$/.exec(u.pathname); if (mm && u.searchParams.get('comp') === 'metadata') return send(200, '', { 'x-ms-approximate-messages-count': String(q(mm[1]).length) }); return send(404); }
      const list = q(m[1]); const t = now();
      if (req.method === 'POST' && !m[2]) { if (role !== 'sender') return send(403); const text = /<MessageText>([\s\S]*?)<\/MessageText>/.exec(body)?.[1] ?? ''; list.push({ id: randomBytes(8).toString('hex'), text, visibleAt: 0, count: 0, receipt: '' }); return send(201); }
      if (role !== 'processor') return send(403);
      if (req.method === 'GET' && !m[2] && u.searchParams.get('peekonly') === 'true') return send(200, '<?xml version="1.0"?><QueueMessagesList></QueueMessagesList>', { 'content-type': 'application/xml' });
      if (req.method === 'GET' && !m[2]) {
        const n = Number(u.searchParams.get('numofmessages') ?? 1), vis = Number(u.searchParams.get('visibilitytimeout') ?? 30) * 1000; const out = [];
        for (const e of list) { if (out.length >= n) break; if (e.visibleAt <= t) { e.visibleAt = t + vis; e.count++; e.receipt = randomBytes(6).toString('hex'); out.push(e); } }
        return send(200, `<?xml version="1.0"?><QueueMessagesList>${out.map((e) => `<QueueMessage><MessageId>${e.id}</MessageId><PopReceipt>${e.receipt}</PopReceipt><DequeueCount>${e.count}</DequeueCount><MessageText>${e.text}</MessageText></QueueMessage>`).join('')}</QueueMessagesList>`, { 'content-type': 'application/xml' });
      }
      const e = list.find((x) => x.id === m[2]); if (!e || e.receipt !== u.searchParams.get('popreceipt')) return send(404);
      if (req.method === 'DELETE') { list.splice(list.indexOf(e), 1); return send(204); }
      if (req.method === 'PUT') { e.visibleAt = t + Number(u.searchParams.get('visibilitytimeout') ?? 0) * 1000; e.receipt = randomBytes(6).toString('hex'); return send(204, '', { 'x-ms-popreceipt': e.receipt }); }
      send(405);
    });
  });
  return new Promise((resolve) => srv.listen(0, '127.0.0.1', () => {
    const port = srv.address().port;
    resolve({ port, url: `http://127.0.0.1:${port}`, authority: `http://127.0.0.1:${port}`, endpoint: `http://127.0.0.1:${port}`, queues, stats, close: () => new Promise((r) => { srv.close(r); srv.closeAllConnections(); }),
      register: (clientId, certPem, role) => { const der = Buffer.from(certPem.replace(/-----[^-]+-----|\s+/g, ''), 'base64'); registered[clientId] = { certPem, role, x5t: createHash('sha256').update(der).digest('base64url') }; } });
  }));
}
