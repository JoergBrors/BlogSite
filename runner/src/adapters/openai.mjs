import { createLlmAdapter } from './llm.mjs';
// OpenAI Responses API (https://platform.openai.com/docs/api-reference/responses), ohne SDK (nur fetch). Schlüssel: OPENAI_API_KEY in der Runner-Umgebung.
// Ein im Providerprofil hinterlegter Endpunkt auf /chat/completions (OpenAI-kompatible Gateways) bleibt im Chat-Format.
// Websuche (ADR-RESEARCH-007): nur im Responses-Format, nur auf ausdrückliche Einstellung der Komponente, mit Begrenzung der Werkzeugaufrufe.
const isChat = (url) => /\/chat\/completions\/?$/.test(String(url ?? ''));

const responsesText = (j) => {
  if (typeof j.output_text === 'string' && j.output_text) return j.output_text;
  return (Array.isArray(j.output) ? j.output : []).filter((o) => o?.type === 'message').flatMap((o) => (Array.isArray(o.content) ? o.content : [])).filter((c) => c?.type === 'output_text').map((c) => c.text).join('');
};
const searchCount = (j) => (Array.isArray(j.output) ? j.output : []).filter((o) => o?.type === 'web_search_call').length;
const responsesSources = (j) => (Array.isArray(j.output) ? j.output : []).filter((o) => o?.type === 'message').flatMap((o) => (Array.isArray(o.content) ? o.content : []))
  .flatMap((c) => (Array.isArray(c?.annotations) ? c.annotations : [])).filter((a) => a?.type === 'url_citation' && typeof a.url === 'string').map((a) => ({ uri: a.url, title: a.title }));

export const openaiSpec = {
  name: 'openai', endpoint: 'https://api.openai.com/v1/responses', keyEnv: 'OPENAI_API_KEY',
  supportsWebSearch: (url) => !isChat(url),
  batchable: (url) => !isChat(url), // Responses-Körper ist für /v1/batches (Endpunkt /v1/responses) geeignet; im Chat-Gateway-Format nicht (ADR-AI-006)
  headers: (key) => ({ authorization: `Bearer ${key}` }),
  body: ({ maxTokens = 4096, model, system, user, url, webSearch = false, maxToolCalls = 4 }) => (isChat(url)
    ? { model, max_completion_tokens: maxTokens, messages: [{ role: 'system', content: system }, { role: 'user', content: user }] }
    : { model, instructions: system, input: user, max_output_tokens: maxTokens, store: false, ...(webSearch ? { tools: [{ type: 'web_search' }], tool_choice: 'required', max_tool_calls: maxToolCalls } : {}) }), // store:false: nichts beim Anbieter ablegen
  parse: (j) => {
    if (Array.isArray(j.choices)) return { text: j.choices[0].message.content, inTokens: j.usage?.prompt_tokens, outTokens: j.usage?.completion_tokens, id: j.id };
    if (j.status === 'failed' || j.error) throw new Error('responses_failed');
    const text = responsesText(j);
    if (!text) throw new Error('responses_empty');
    return { text, inTokens: j.usage?.input_tokens, outTokens: j.usage?.output_tokens, id: j.id, sources: responsesSources(j), searches: searchCount(j) };
  },
};
export const openai = (opts) => createLlmAdapter(openaiSpec, opts);
