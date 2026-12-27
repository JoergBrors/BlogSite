import { createLlmAdapter } from './llm.mjs';
// Anthropic Messages API (https://docs.anthropic.com/en/api/messages). Schlüssel: ANTHROPIC_API_KEY in der Runner-Umgebung.
export const anthropicSpec = {
  name: 'anthropic', endpoint: 'https://api.anthropic.com/v1/messages', keyEnv: 'ANTHROPIC_API_KEY',
  headers: (key) => ({ 'x-api-key': key, 'anthropic-version': '2023-06-01' }),
  body: ({ maxTokens = 4096, model, system, user }) => ({ model, max_tokens: maxTokens, system, messages: [{ role: 'user', content: user }] }),
  parse: (j) => ({ text: j.content.filter((b) => b.type === 'text').map((b) => b.text).join(''), inTokens: j.usage?.input_tokens, outTokens: j.usage?.output_tokens, id: j.id }),
};
export const anthropic = (opts) => createLlmAdapter(anthropicSpec, opts);
