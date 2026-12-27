import { createLlmAdapter } from './llm.mjs';
// OpenAI Chat Completions (https://platform.openai.com/docs/api-reference/chat). Schlüssel: OPENAI_API_KEY in der Runner-Umgebung.
export const openaiSpec = {
  name: 'openai', endpoint: 'https://api.openai.com/v1/chat/completions', keyEnv: 'OPENAI_API_KEY',
  headers: (key) => ({ authorization: `Bearer ${key}` }),
  body: ({ maxTokens = 4096, model, system, user }) => ({ model, max_completion_tokens: maxTokens, messages: [{ role: 'system', content: system }, { role: 'user', content: user }] }),
  parse: (j) => ({ text: j.choices[0].message.content, inTokens: j.usage?.prompt_tokens, outTokens: j.usage?.completion_tokens, id: j.id }),
};
export const openai = (opts) => createLlmAdapter(openaiSpec, opts);
