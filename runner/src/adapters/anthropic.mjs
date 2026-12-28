import { createLlmAdapter } from './llm.mjs';
// Anthropic Messages API (https://docs.anthropic.com/en/api/messages). Schlüssel: ANTHROPIC_API_KEY in der Runner-Umgebung.
export const anthropicSpec = {
  name: 'anthropic', endpoint: 'https://api.anthropic.com/v1/messages', keyEnv: 'ANTHROPIC_API_KEY',
  headers: (key) => ({ 'x-api-key': key, 'anthropic-version': '2023-06-01' }),
  supportsWebSearch: () => true, // serverseitiges Werkzeug web_search, Aufrufe über max_uses begrenzt (ADR-RESEARCH-008)
  body: ({ maxTokens = 4096, model, system, user, webSearch = false, maxToolCalls = 4 }) => ({ model, max_tokens: maxTokens, system, messages: [{ role: 'user', content: user }], ...(webSearch ? { tools: [{ type: 'web_search_20250305', name: 'web_search', max_uses: maxToolCalls }] } : {}) }),
  parse: (j) => {
    const blocks = Array.isArray(j.content) ? j.content : [];
    const results = blocks.filter((b) => b?.type === 'web_search_tool_result' && Array.isArray(b.content)).flatMap((b) => b.content).filter((r) => r?.type === 'web_search_result' && typeof r.url === 'string').map((r) => ({ uri: r.url, title: r.title }));
    const cited = blocks.filter((b) => b?.type === 'text').flatMap((b) => (Array.isArray(b.citations) ? b.citations : [])).filter((c) => typeof c?.url === 'string').map((c) => ({ uri: c.url, title: c.title }));
    return { text: blocks.filter((b) => b?.type === 'text').map((b) => b.text).join(''), inTokens: j.usage?.input_tokens, outTokens: j.usage?.output_tokens, id: j.id, sources: [...cited, ...results], searches: blocks.filter((b) => b?.type === 'server_tool_use' && b.name === 'web_search').length };
  },
};
export const anthropic = (opts) => createLlmAdapter(anthropicSpec, opts);
