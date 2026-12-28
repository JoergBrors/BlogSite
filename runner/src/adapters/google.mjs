import { createLlmAdapter } from './llm.mjs';
// Google Gemini (generateContent). Schlüssel: GOOGLE_API_KEY in der Runner-Umgebung, nur im Header (nie in der URL).
export const googleSpec = {
  name: 'google', keyEnv: 'GOOGLE_API_KEY',
  endpoint: ({ model }) => {
    if (!/^[A-Za-z0-9._-]{1,80}$/.test(model)) throw Object.assign(new Error('Modellname ungültig'), { code: 'runner_error', retryable: false });
    return `https://generativelanguage.googleapis.com/v1beta/models/${model}:generateContent`;
  },
  supportsWebSearch: () => true, // Grounding mit Google Search (ADR-RESEARCH-008)
  headers: (key) => ({ 'x-goog-api-key': key }),
  body: ({ maxTokens = 4096, system, user, webSearch }) => ({ systemInstruction: { parts: [{ text: system }] }, contents: [{ role: 'user', parts: [{ text: user }] }], generationConfig: { maxOutputTokens: maxTokens }, ...(webSearch ? { tools: [{ google_search: {} }] } : {}) }),
  parse: (j) => ({ text: j.candidates[0].content.parts.filter((p) => !p.thought).map((p) => p.text ?? '').join(''), sources: (j.candidates[0].groundingMetadata?.groundingChunks ?? []).map((c) => c?.web).filter(Boolean), inTokens: j.usageMetadata?.promptTokenCount, outTokens: j.usageMetadata?.candidatesTokenCount, id: j.responseId, searches: Array.isArray(j.candidates[0].groundingMetadata?.webSearchQueries) ? j.candidates[0].groundingMetadata.webSearchQueries.length : (j.candidates[0].groundingMetadata ? undefined : 0) }),
};
export const google = (opts) => createLlmAdapter(googleSpec, opts);
