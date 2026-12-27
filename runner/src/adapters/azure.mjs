import { createLlmAdapter } from './llm.mjs';
// Azure AI Foundry / Azure OpenAI (Chat Completions, Bereitstellungsname als Modell). Schlüssel: AZURE_AI_API_KEY, Endpunkt: AZURE_AI_ENDPOINT
// (nur https auf Azure-Domänen; der Endpunkt kommt aus der Runner-Umgebung, nie vom Server).
const HOST = /^[a-z0-9-]+\.(openai\.azure\.com|services\.ai\.azure\.com|cognitiveservices\.azure\.com)$/;
export const azureSpec = {
  name: 'azure', keyEnv: 'AZURE_AI_API_KEY',
  endpoint: ({ model, env }) => {
    let u; try { u = new URL(env.AZURE_AI_ENDPOINT); } catch { u = null; }
    if (!u || u.protocol !== 'https:' || u.username || u.port || !HOST.test(u.hostname) || !/^[A-Za-z0-9._-]{1,64}$/.test(model)) throw Object.assign(new Error('Azure-Endpunkt ungültig'), { code: 'runner_error', retryable: false });
    return `https://${u.hostname}/openai/deployments/${model}/chat/completions?api-version=${encodeURIComponent(env.AZURE_AI_API_VERSION || '2024-10-21')}`;
  },
  headers: (key) => ({ 'api-key': key }),
  body: ({ maxTokens = 4096, system, user }) => ({ max_completion_tokens: maxTokens, messages: [{ role: 'system', content: system }, { role: 'user', content: user }] }),
  parse: (j) => ({ text: j.choices[0].message.content, inTokens: j.usage?.prompt_tokens, outTokens: j.usage?.completion_tokens, id: j.id }),
};
export const azure = (opts) => createLlmAdapter(azureSpec, opts);
