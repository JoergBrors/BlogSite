// Modellaufruf des Agenten: Schlüssel nur aus der Agent-Umgebung (ANTHROPIC_API_KEY / OPENAI_API_KEY, bevorzugt Key-Vault-Referenz).
import { anthropicSpec } from '../../runner/src/adapters/anthropic.mjs';
import { openaiSpec } from '../../runner/src/adapters/openai.mjs';
import { normalizeOutputLoose } from './text.mjs';

export function createLlm({ env = process.env, fetchImpl = fetch, mockText } = {}) {
  return async function llm({ system, user, model, provider = 'anthropic' }) {
    if (provider === 'mock') return mockText ?? `Mock-Recherche: ${user.slice(0, 80)}`;
    const spec = provider === 'openai' ? openaiSpec : anthropicSpec;
    const key = env[spec.keyEnv];
    if (!key || !model) throw new Error('Modell-Zugang nicht konfiguriert');
    const r = await fetchImpl(spec.endpoint, { method: 'POST', redirect: 'manual', headers: { 'content-type': 'application/json', ...spec.headers(key) }, body: JSON.stringify(spec.body({ model, system, user })) });
    if (!r.ok) throw new Error(`provider ${r.status}`);
    return normalizeOutputLoose(spec.parse(await r.json()).text);
  };
}
