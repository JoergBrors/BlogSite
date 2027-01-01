// Deterministische Dokument-Extraktion (ADR-CATALOG-015): HTML/JSON/Text/Markdown → Abschnitte. Kein JavaScript-Rendering, keine KI. Inhalte bleiben unvertrauenswürdige Daten.
const ENT = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ', ndash: '–', mdash: '—', hellip: '…', auml: 'ä', ouml: 'ö', uuml: 'ü', Auml: 'Ä', Ouml: 'Ö', Uuml: 'Ü', szlig: 'ß' };
const decode = (s) => s.replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (m, e) => { if (e[0] === '#') { const c = e[1].toLowerCase() === 'x' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10); return c > 0 && c < 0x10ffff ? String.fromCodePoint(c) : ' '; } return ENT[e] ?? m; });
const clean = (s) => decode(s.replace(/<[^>]*>/g, ' ')).replace(/[ \t\u00a0]+/g, ' ').replace(/\s*\n\s*/g, '\n').trim();

/** Text verlustfrei in Stücke von höchstens `max` Zeichen teilen: bevorzugt an Absatz-, dann Zeilen-, dann Satzgrenze, sonst hart. Die Stücke ergeben zusammengesetzt den Text (bis auf Rand-Leerraum). */
export function chunkText(text, max = 3500) {
  const out = []; let rest = String(text ?? '').trim();
  while (rest.length > max) {
    const win = rest.slice(0, max); let cut = Math.max(win.lastIndexOf('\n\n'), 0);
    if (cut < max * 0.5) cut = win.lastIndexOf('\n'); if (cut < max * 0.5) { const m = [...win.matchAll(/[.!?…]["')\]]?\s/g)].pop(); cut = m ? m.index + m[0].length : -1; }
    if (cut < max * 0.3) cut = max; // harte Teilung nur ohne geeignete Grenze
    out.push(rest.slice(0, cut).trim()); rest = rest.slice(cut).trim();
  }
  if (rest) out.push(rest); return out;
}
/**
 * Abschnitte verlustfrei verpacken: lange Abschnitte werden in Folgeabschnitte „Überschrift (Teil n/m)“ geteilt. Gekürzt wird nur, wenn mehr als `maxSections` Abschnitte entstehen;
 * das wird ausdrücklich gemeldet (truncated, originalChars, storedChars, droppedSections) und nie stillschweigend getan.
 */
export function packSections(sections, { maxSections = 200, maxChars = 3500 } = {}) {
  const out = []; let original = 0;
  for (const s of sections) {
    const parts = chunkText(s.t, maxChars); original += String(s.t ?? '').trim().length;
    parts.forEach((t, i) => out.push({ h: parts.length > 1 ? `${s.h ? s.h + ' ' : ''}(Teil ${i + 1}/${parts.length})`.slice(0, 200) : s.h, t }));
  }
  const kept = out.slice(0, maxSections); const stored = kept.reduce((n, s) => n + s.t.length, 0);
  return { sections: kept, truncation: { truncated: out.length > kept.length, originalChars: original, storedChars: stored, droppedSections: out.length - kept.length } };
}
export function htmlToDoc(html, { maxSections = 200, maxChars = 3500 } = {}) {
  let h = String(html).replace(/<!--[\s\S]*?-->/g, ' ').replace(/<(script|style|noscript|svg|template|iframe)[\s\S]*?<\/\1>/gi, ' ');
  const title = clean((/<title[^>]*>([\s\S]*?)<\/title>/i.exec(h) ?? [])[1] ?? '').slice(0, 300);
  const main = /<(main|article)\b[^>]*>([\s\S]*?)<\/\1>/i.exec(h); if (main) h = main[2]; else h = h.replace(/<(nav|header|footer|aside|form)\b[\s\S]*?<\/\1>/gi, ' ');
  h = h.replace(/<h([1-3])\b[^>]*>([\s\S]*?)<\/h\1>/gi, (m, l, t) => `\n@@H@@${clean(t)}\n`)
    .replace(/<tr\b[^>]*>([\s\S]*?)<\/tr>/gi, (m, r) => '\n' + [...r.matchAll(/<t[dh]\b[^>]*>([\s\S]*?)<\/t[dh]>/gi)].map((c) => clean(c[1])).join(' | ') + '\n')
    .replace(/<li\b[^>]*>/gi, '\n- ').replace(/<\/(p|div|section|ul|ol|table|pre|blockquote)>|<br\s*\/?>/gi, '\n');
  const sections = []; let cur = { h: '', t: '' };
  for (const line of clean(h).split('\n')) {
    if (line.startsWith('@@H@@')) { if (cur.t.trim()) sections.push(cur); cur = { h: line.slice(5).slice(0, 200), t: '' }; } else if (line) cur.t += (cur.t ? '\n' : '') + line;
  }
  if (cur.t.trim() || cur.h) sections.push(cur);
  return { title: title || sections[0]?.h || '', ...packSections(sections.filter((s) => s.t.trim()), { maxSections, maxChars }) };
}
export function textToDoc(text, markdown = false, { maxSections = 200, maxChars = 3500 } = {}) {
  const sections = []; let cur = { h: '', t: '' };
  for (const line of String(text).replace(/\r/g, '').split('\n')) {
    const m = markdown ? /^#{1,3}\s+(.+)$/.exec(line) : null;
    if (m) { if (cur.t.trim()) sections.push(cur); cur = { h: m[1].slice(0, 200), t: '' }; } else cur.t += line + '\n';
  }
  if (cur.t.trim()) sections.push(cur);
  return { title: sections[0]?.h ?? '', ...packSections(sections.filter((s) => s.t.trim()), { maxSections, maxChars }) };
}
export function jsonToDoc(text, { maxChars = 3500, maxSections = 200 } = {}) {
  let j; try { j = JSON.parse(text); } catch { return null; }
  return { title: typeof j?.title === 'string' ? j.title.slice(0, 300) : '', ...packSections([{ h: 'JSON', t: JSON.stringify(j) }], { maxSections, maxChars }) };
}
export function contentKind(ct) {
  const c = String(ct ?? '').toLowerCase();
  if (c.includes('text/html') || c.includes('application/xhtml')) return 'html';
  if (c.includes('json')) return 'json';
  if (c.includes('markdown')) return 'markdown';
  if (c.startsWith('text/plain')) return 'text';
  return null;
}
