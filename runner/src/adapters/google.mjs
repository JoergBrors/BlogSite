import { createLlmAdapter } from './llm.mjs';
// Google Gemini (generateContent). Schlüssel: GOOGLE_API_KEY in der Runner-Umgebung, nur im Header (nie in der URL).
export const googleSpec = {
  name: 'google', keyEnv: 'GOOGLE_API_KEY',
  endpoint: ({ model }) => {
    if (!/^[A-Za-z0-9._-]{1,80}$/.test(model)) throw Object.assign(new Error('Modellname ungültig'), { code: 'runner_error', retryable: false });
    return `https://generativelanguage.googleapis.com/v1beta/models/${model}:generateContent`;
  },
  headers: (key) => ({ 'x-goog-api-key': key }),
  body: ({ system, user }) => ({ systemInstruction: { parts: [{ text: system }] }, contents: [{ role: 'user', parts: [{ text: user }] }], generationConfig: { maxOutputTokens: 4096 } }),
  parse: (j) => ({ text: j.candidates[0].content.parts.map((p) => p.text ?? '').join(''), inTokens: j.usageMetadata?.promptTokenCount, outTokens: j.usageMetadata?.candidatesTokenCount, id: j.responseId }),
};
export const google = (opts) => createLlmAdapter(googleSpec, opts);
