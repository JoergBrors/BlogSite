// Deterministische Dokument-Extraktion (ADR-CATALOG-015): HTML/JSON/Text/Markdown → Abschnitte. Kein JavaScript-Rendering, keine KI. Inhalte bleiben unvertrauenswürdige Daten.
const ENT = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ', ndash: '–', mdash: '—', hellip: '…', auml: 'ä', ouml: 'ö', uuml: 'ü', Auml: 'Ä', Ouml: 'Ö', Uuml: 'Ü', szlig: 'ß' };
const decode = (s) => s.replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (m, e) => { if (e[0] === '#') { const c = e[1].toLowerCase() === 'x' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10); return c > 0 && c < 0x10ffff ? String.fromCodePoint(c) : ' '; } return ENT[e] ?? m; });
const clean = (s) => decode(s.replace(/<[^>]*>/g, ' ')).replace(/[ \t\u00a0]+/g, ' ').replace(/\s*\n\s*/g, '\n').trim();

export function htmlToDoc(html, { maxSections = 40, maxChars = 4000 } = {}) {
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
  return { title: title || sections[0]?.h || '', sections: sections.filter((s) => s.t.trim()).slice(0, maxSections).map((s) => ({ h: s.h, t: s.t.slice(0, maxChars) })) };
}
export function textToDoc(text, markdown = false, { maxSections = 40, maxChars = 4000 } = {}) {
  const sections = []; let cur = { h: '', t: '' };
  for (const line of String(text).replace(/\r/g, '').split('\n')) {
    const m = markdown ? /^#{1,3}\s+(.+)$/.exec(line) : null;
    if (m) { if (cur.t.trim()) sections.push(cur); cur = { h: m[1].slice(0, 200), t: '' }; } else cur.t += line + '\n';
  }
  if (cur.t.trim()) sections.push(cur);
  return { title: sections[0]?.h ?? '', sections: sections.slice(0, maxSections).map((s) => ({ h: s.h, t: s.t.trim().slice(0, maxChars) })) };
}
export function jsonToDoc(text, { maxChars = 4000 } = {}) {
  let j; try { j = JSON.parse(text); } catch { return null; }
  return { title: typeof j?.title === 'string' ? j.title.slice(0, 300) : '', sections: [{ h: 'JSON', t: JSON.stringify(j).slice(0, maxChars) }] };
}
export function contentKind(ct) {
  const c = String(ct ?? '').toLowerCase();
  if (c.includes('text/html') || c.includes('application/xhtml')) return 'html';
  if (c.includes('json')) return 'json';
  if (c.includes('markdown')) return 'markdown';
  if (c.startsWith('text/plain')) return 'text';
  return null;
}
