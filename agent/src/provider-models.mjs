// Modell-Discovery und Authentifizierungstest (ADR-PLATFORM-011): kostenloser Aufruf der Modellliste des Anbieters.
// Der Schlüssel wird nur hier lokal gelesen, nur im Header gesendet und nie gemeldet; gemeldet werden Modellnamen und ein Statuscode.
const SPECS = {
  openai: { url: 'https://api.openai.com/v1/models', headers: (k) => ({ authorization: `Bearer ${k}` }), names: (j) => (j.data ?? []).map((m) => m.id) },
  anthropic: { url: 'https://api.anthropic.com/v1/models?limit=100', headers: (k) => ({ 'x-api-key': k, 'anthropic-version': '2023-06-01' }), names: (j) => (j.data ?? []).map((m) => m.id) },
  google: { url: 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=100', headers: (k) => ({ 'x-goog-api-key': k }),
    names: (j) => (j.models ?? []).filter((m) => !m.supportedGenerationMethods || m.supportedGenerationMethods.includes('generateContent')).map((m) => String(m.name).replace(/^models\//, '')) },
};
const NAME = /^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,79}$/;

/** @returns {Promise<{code:string, data?:object}>} Codes: ok, no_secret, unauthorized, manual, unsupported, network, bad_response */
export async function discoverModels({ provider, secretRef }, { secretValue, fetchImpl = fetch } = {}) {
  if (provider === 'mock') return { code: 'ok', data: { n: 1, m: ['mock'] } };
  const spec = SPECS[provider];
  if (!spec) return { code: 'manual', data: { n: 0, m: [] } }; // z. B. Azure Foundry: Deployments sind frei benannt
  const key = secretRef ? secretValue(secretRef) : null;
  if (!key) return { code: 'no_secret' };
  let r;
  try { r = await fetchImpl(spec.url, { headers: { accept: 'application/json', ...spec.headers(key) }, redirect: 'error', signal: AbortSignal.timeout(15000) }); } catch { return { code: 'network' }; }
  if (r.status === 401 || r.status === 403 || r.status === 400) return { code: 'unauthorized' };
  if (r.status !== 200) return { code: 'http_' + r.status };
  let j; try { j = await r.json(); } catch { return { code: 'bad_response' }; }
  const all = [...new Set(spec.names(j).filter((n) => NAME.test(n)))].sort();
  const m = []; let len = 0;
  for (const n of all) { if (len + n.length + 4 > 1800) break; m.push(n); len += n.length + 4; }
  return { code: 'ok', data: { n: all.length, m } };
}
