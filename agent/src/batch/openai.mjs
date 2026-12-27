// OpenAI-Batch-Provider auf Basis der Responses API (ADR-AI-006). Nur fetch, kein SDK. Ablauf laut OpenAI-Dokumentation:
// JSONL-Datei (custom_id, method, url, body) → POST /v1/files (purpose batch) → POST /v1/batches (endpoint /v1/responses, Fenster 24h)
// → GET /v1/batches/{id} → Ergebnis aus output_file_id (GET /v1/files/{id}/content). Der Schlüssel wird nie gespeichert oder protokolliert.
const BASE = 'https://api.openai.com';
const err = (code, retryable = false) => Object.assign(new Error(code), { code, retryable });

export class OpenAiBatchProvider {
  constructor({ key, fetchImpl = fetch, base = BASE }) { Object.assign(this, { key, fetchImpl, base }); }
  async #call(path, init = {}) {
    let res;
    try { res = await this.fetchImpl(this.base + path, { ...init, headers: { authorization: `Bearer ${this.key}`, ...(init.headers ?? {}) } }); } catch { throw err('provider_timeout', true); }
    if (res.status === 401 || res.status === 403) throw err('provider_auth');
    if (res.status === 429 || res.status >= 500) throw err('provider_error', true);
    if (!res.ok) throw err('provider_rejected');
    return res;
  }
  /** payload: { customId, body } – body ist der Responses-Anfragekörper (store:false). */
  async submit({ customId, body }) {
    const line = JSON.stringify({ custom_id: customId, method: 'POST', url: '/v1/responses', body });
    const form = new FormData();
    form.append('purpose', 'batch');
    form.append('file', new Blob([line + '\n'], { type: 'application/jsonl' }), 'batch.jsonl');
    const f = await (await this.#call('/v1/files', { method: 'POST', body: form })).json();
    if (typeof f?.id !== 'string') throw err('invalid_output');
    const b = await (await this.#call('/v1/batches', { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ input_file_id: f.id, endpoint: '/v1/responses', completion_window: '24h' }) })).json();
    if (typeof b?.id !== 'string') throw err('invalid_output');
    return { batchId: b.id };
  }
  async poll(id) {
    if (!/^[A-Za-z0-9_-]{1,80}$/.test(String(id))) throw err('invalid_output');
    const b = await (await this.#call(`/v1/batches/${id}`)).json();
    const st = b?.status;
    if (['validating', 'in_progress', 'finalizing', 'cancelling'].includes(st)) return { state: 'in_progress' };
    if (st === 'expired') return { state: 'expired' };
    if (st === 'failed' || st === 'cancelled') return { state: 'failed' };
    if (st !== 'completed') return { state: 'in_progress' };
    const fid = b.output_file_id;
    if (typeof fid !== 'string' || !/^[A-Za-z0-9_-]{1,80}$/.test(fid)) return { state: 'failed' }; // alle Anfragen fehlgeschlagen: nur error_file_id
    const text = await (await this.#call(`/v1/files/${fid}/content`)).text();
    for (const l of text.split('\n')) {
      if (!l.trim()) continue;
      let o; try { o = JSON.parse(l); } catch { continue; }
      if (o?.response?.status_code === 200 && o.response.body) return { state: 'completed', result: JSON.stringify(o.response.body) };
      return { state: 'failed' };
    }
    return { state: 'failed' };
  }
}
