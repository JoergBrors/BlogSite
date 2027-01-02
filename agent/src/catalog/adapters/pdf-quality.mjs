// Deterministische Textqualitätsprüfung für extrahierte PDF-Seiten (P1 PDF Extraction Quality). Reine Funktionen, keine Ein-/Ausgabe, kein LLM.
// Schwellen sind Konstanten (nachvollziehbar, testbar). Unzuverlässiger Text wird nie stillschweigend bereinigt: er wird gemessen und ausgewiesen.
export const THRESHOLDS = Object.freeze({ degraded: { control: 0.005, replacement: 0.01, privateUse: 0.02, undecoded: 0.01 }, unreliable: { control: 0.05, replacement: 0.1, privateUse: 0.3, undecoded: 0.1 }, minLetterRatio: 0.3, coverageMin: 0.5, docUnreliableShare: 0.5 });
const CONTROL = /[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f-\u009f]/g; const PRIVATE = /[\uE000-\uF8FF]/g; const REPL = /\uFFFD/g; const LETTER = /\p{L}/gu;
const r4 = (n) => Math.round(n * 10000) / 10000;

/** Ein Text (eine Seite) bewerten. @param {{codes?:number, undecoded?:number}} dec Zähler aus der Dekodierung */
export function assessText(text, dec = {}) {
  const t = String(text ?? ''); const chars = [...t.replace(/\s+/g, '')].length;
  if (!chars) return { status: 'empty', chars: 0, controlRatio: 0, replacementRatio: 0, privateUseRatio: 0, letterRatio: 0, undecodedRatio: 0, causes: [] };
  const n = (re) => (t.match(re) ?? []).length; const control = n(CONTROL) / chars; const repl = n(REPL) / chars; const priv = n(PRIVATE) / chars; const letters = n(LETTER) / chars;
  const und = dec.codes ? (dec.undecoded ?? 0) / dec.codes : 0; const T = THRESHOLDS; const causes = [];
  if (control > T.degraded.control) causes.push('control_characters'); if (repl > T.degraded.replacement) causes.push('replacement_characters'); if (priv > T.degraded.privateUse) causes.push('private_use_glyphs'); if (und > T.degraded.undecoded) causes.push('cid_unmapped');
  if (letters < T.minLetterRatio) causes.push('low_letter_ratio');
  const bad = control > T.unreliable.control || repl > T.unreliable.replacement || priv > T.unreliable.privateUse || und > T.unreliable.undecoded || (letters < T.minLetterRatio && causes.length > 1);
  return { status: bad ? 'unreliable' : causes.length ? 'degraded' : 'good', chars, controlRatio: r4(control), replacementRatio: r4(repl), privateUseRatio: r4(priv), letterRatio: r4(letters), undecodedRatio: r4(und), causes };
}

/**
 * Dokumentqualität aus Seitenbewertungen. `fonts` = {total, undecodable, causes:[]}. Ergebnis: Status good|degraded|unreliable, Kennzahlen, Ursachencodes, unzuverlässige Seiten.
 * @param {{n:number, q:object}[]} pages
 */
export function assessDocument(pages, fonts = { total: 0, undecodable: 0, causes: [] }, { pagesTotal = pages.length } = {}) {
  const T = THRESHOLDS; const withText = pages.filter((p) => p.q.status !== 'empty'); const chars = withText.reduce((a, p) => a + p.q.chars, 0);
  const unreliable = withText.filter((p) => p.q.status === 'unreliable'); const degraded = withText.filter((p) => p.q.status === 'degraded'); const uChars = unreliable.reduce((a, p) => a + p.q.chars, 0);
  const wavg = (k) => (chars ? r4(withText.reduce((a, p) => a + p.q[k] * p.q.chars, 0) / chars) : 0);
  const good = withText.filter((p) => p.q.status === 'good').length; const coverage = pagesTotal ? r4(good / pagesTotal) : 0; const causes = new Set(fonts.causes ?? []);
  for (const p of withText) for (const c of p.q.causes) causes.add(c);
  if (pagesTotal && withText.length < pagesTotal) causes.add('pages_without_text');
  if (pagesTotal && coverage < T.coverageMin) causes.add('low_page_coverage');
  let status = !withText.length ? 'empty' : chars && uChars / chars > T.docUnreliableShare ? 'unreliable' : unreliable.length || degraded.length || (fonts.undecodable ?? 0) > 0 ? 'degraded' : 'good';
  if (status === 'good' && coverage < T.coverageMin) status = 'degraded';
  return { status, reliable: status === 'good', metrics: { pagesTotal, pagesWithText: withText.length, pagesGood: good, pageCoverage: coverage, chars, controlRatio: wavg('controlRatio'), replacementRatio: wavg('replacementRatio'), privateUseRatio: wavg('privateUseRatio'), undecodedRatio: wavg('undecodedRatio'), fontsTotal: fonts.total ?? 0, fontsUndecodable: fonts.undecodable ?? 0 }, causes: [...causes].sort(), unreliablePages: unreliable.map((p) => p.n), degradedPages: degraded.map((p) => p.n) };
}
