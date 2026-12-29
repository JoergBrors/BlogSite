// Kapitelweise Generierung (ADR-AI-008): Gliederung → je Kapitel ein Aufruf → deterministisches Zusammensetzen.
// Zwischenergebnisse liegen NUR im Arbeitsspeicher (ADR-AGENT-005: keine Klartext-Ergebnisse in der lokalen Datenbank); bei Neustart wird neu begonnen.
// Eine Wiederholung des Laufs (gleicher run_key) nutzt fertige Kapitel und erzeugt nur die fehlenden neu, mit höherem Budget.
import { ProviderError } from '../../../runner/src/runner.mjs';

export const CHAPTER_DEPTHS = ['detail', 'deep'];
const TTL_MS = 2 * 3_600_000;
const MIN_CHAPTERS = 2, MAX_CHAPTERS = 8;

export class ChapterStore {
  #m = new Map();
  constructor(now = Date.now) { this.now = now; }
  #sweep() { const t = this.now(); for (const [k, v] of this.#m) if (t - v.at > TTL_MS) this.#m.delete(k); }
  get(run) { this.#sweep(); return this.#m.get(run) ?? null; }
  ensure(run) { this.#sweep(); let v = this.#m.get(run); if (!v) { v = { at: this.now(), outline: null, done: new Map(), tries: new Map(), pend: { cost: 0, known: true } }; this.#m.set(run, v); } v.at = this.now(); return v; }
  drop(run) { this.#m.delete(run); }
}

export const OUTLINE_TASK = '\n\n# Aufgabe: Gliederung\nSchreibe NOCH KEINEN Artikel. Antworte ausschließlich mit JSON (ohne Erklärung): {"title":"…","summary":"1–2 Sätze","chapters":[{"id":"kleinbuchstaben-mit-bindestrich","title":"…","focus":"was dieses Kapitel anhand der Quellen behandelt"}]} mit 3 bis 8 Kapiteln. Nur Themen, die die Quellen belegen.';
export const chapterTask = (c, outline) => `\n\n# Aufgabe: Kapitel\nSchreibe NUR das Kapitel „${c.title}“ (Schwerpunkt: ${c.focus}) des Artikels „${outline.title}“ als Markdown, beginnend mit der Überschrift „## ${c.title}“. Kein Frontmatter, keine Einleitung des Gesamtartikels, kein Quellenverzeichnis. Überschneide dich nicht mit den anderen Kapiteln: ${outline.chapters.filter((x) => x.id !== c.id).map((x) => x.title).join('; ') || '–'}. Belege Aussagen aus den Quellen; kennzeichne Lücken.`;

/** Prüft die Gliederung des Modells streng; wirft invalid_output bei Abweichung. */
export function parseOutline(text) {
  let o; try { o = JSON.parse(String(text).trim()); } catch { throw new ProviderError('invalid_output', true, undefined, 'gliederung_kein_json'); }
  const str = (v, n) => (typeof v === 'string' ? v.replace(/[\r\n<>]/g, ' ').replace(/\s+/g, ' ').trim().slice(0, n) : '');
  const title = str(o?.title, 120); const summary = str(o?.summary, 400);
  const list = Array.isArray(o?.chapters) ? o.chapters : [];
  const seen = new Set(); const chapters = [];
  for (const c of list.slice(0, MAX_CHAPTERS)) {
    const id = String(c?.id ?? '').toLowerCase(); const t = str(c?.title, 100); const focus = str(c?.focus, 300);
    if (!/^[a-z0-9][a-z0-9-]{0,40}$/.test(id) || !t || seen.has(id)) throw new ProviderError('invalid_output', true, undefined, 'gliederung_ungueltig');
    seen.add(id); chapters.push({ id, title: t, focus: focus || t });
  }
  if (!title || chapters.length < MIN_CHAPTERS) throw new ProviderError('invalid_output', true, undefined, 'gliederung_ungueltig');
  return { title, summary, chapters };
}

// Kosten erfolgreicher Aufrufe sammeln sich und werden mit dem Endergebnis gemeldet; Fehlversuche meldet der Fehler (der Scheduler bucht sie) – nie doppelt, unbekannt bleibt unbekannt.
const addCost = (st, c) => { if (Number.isInteger(c) && c >= 0) st.pend.cost += c; else st.pend.known = false; };
const takePending = (st) => { const p = st.pend; st.pend = { cost: 0, known: true }; return p; };

/**
 * @param {{call:(o:{append:string,maxTokens:number})=>Promise<{text:string,costCents?:number}>, store:ChapterStore, runKey:string, baseTokens:number, cap?:number}} q
 * @returns {Promise<{text:string, costCents?:number, chapters:number, reused:number}>} text = Artikel mit Frontmatter (noch nicht normalisiert)
 */
export async function generateChaptered({ call, store, runKey, baseTokens, cap = 32000 }) {
  const st = store.ensure(runKey);
  const track = async (o) => {
    try { const r = await call(o); addCost(st, r.costCents); return r; }
    catch (e) { throw e; } // Verbrauch eines Fehlversuchs steht am Fehler (e.usage) und wird vom Scheduler gebucht
  };
  if (!st.outline) st.outline = parseOutline((await track({ append: OUTLINE_TASK, maxTokens: 1500 })).text);
  const o = st.outline; const per = Math.max(1500, Math.ceil(baseTokens / Math.max(1, Math.min(o.chapters.length, 4)))); let reused = 0;
  for (const c of o.chapters) {
    if (st.done.has(c.id)) { reused++; continue; }
    const tries = st.tries.get(c.id) ?? 0; st.tries.set(c.id, tries + 1);
    const maxTokens = Math.min(cap, Math.floor(per * (1 + 0.5 * tries))); // jede Wiederholung desselben Kapitels bekommt mehr Budget
    try { st.done.set(c.id, (await track({ append: chapterTask(c, o), maxTokens })).text); }
    catch (e) {
      if (e instanceof ProviderError && /^antwort_abgeschnitten/.test(e.hint ?? '')) { const x = new ProviderError('invalid_output', true, undefined, `kapitel_abgeschnitten:${c.id}`); x.usage = e.usage; throw x; } // nur dieses Kapitel wiederholen
      throw e;
    }
  }
  const body = o.chapters.map((c) => st.done.get(c.id).replace(/^\s*#{1,2}\s*/, '## ').trim()).join('\n\n');
  const text = `---\ntitle: ${JSON.stringify(o.title)}\n---\n${o.summary ? o.summary + '\n\n' : ''}${body}\n`;
  const p = takePending(st); const out = { text, chapters: o.chapters.length, reused, ...(p.known ? { costCents: p.cost } : {}) };
  store.drop(runKey);
  return out;
}
