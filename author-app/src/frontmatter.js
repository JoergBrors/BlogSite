// Kleine, bewusst strikte YAML-Teilmenge für Artikel-Metadaten. Unbekannte Schlüssel bleiben
// unverändert in `extra` erhalten (ADR-GENERAL: nichts stillschweigend entfernen).
const KNOWN = ['title', 'slug', 'lang', 'translation', 'area', 'summary', 'topics', 'sources', 'ai_generated'];
const LISTS = new Set(['topics', 'sources']);

function unq(v) {
  v = v.trim();
  if (v.startsWith('"')) {
    try { return JSON.parse(v); } catch { throw new Error('Ungültiger Text in Anführungszeichen: ' + v.slice(0, 30)); }
  }
  return v;
}
function q(v) { return /^[\w][\w .,äöüÄÖÜß/@-]*$/.test(v) && !/^(true|false|null|yes|no|~)$/i.test(v) && v.trim() === v ? v : JSON.stringify(v); }

export function parse(text) {
  const src = text.replace(/\r\n?/g, '\n');
  const meta = { title: '', slug: '', lang: 'de', translation: '', area: 'blog', summary: '', topics: [], sources: [], ai_generated: false, extra: '' };
  if (!src.startsWith('---\n')) return { meta, body: src };
  const end = src.indexOf('\n---\n', 3);
  const endEof = src.endsWith('\n---') ? src.length - 4 : -1;
  const close = end >= 0 ? end : endEof;
  if (close < 0) throw new Error('Frontmatter nicht abgeschlossen');
  const head = src.slice(4, close);
  const body = end >= 0 ? src.slice(end + 5) : '';
  const extra = [];
  const lines = head.split('\n');
  for (let i = 0; i < lines.length; i++) {
    const m = /^([A-Za-z_][\w-]*):(?:\s+(.*))?$/.exec(lines[i]);
    if (!m) { if (lines[i].trim()) extra.push(lines[i]); continue; }
    const [, key, raw = ''] = m;
    const block = [];
    while (i + 1 < lines.length && /^(\s+|-\s)/.test(lines[i + 1])) block.push(lines[++i]);
    if (!KNOWN.includes(key)) { extra.push(lines[i - block.length], ...block); continue; }
    if (LISTS.has(key)) {
      const items = raw.startsWith('[') ? flow(raw) : block.map((b) => { const t = /^\s*-\s+(.*)$/.exec(b); if (!t) throw new Error('Listeneintrag erwartet bei ' + key); return unq(t[1]); });
      meta[key] = items;
    } else if (key === 'ai_generated') meta[key] = /^true$/i.test(raw.trim());
    else meta[key] = unq(raw);
  }
  meta.extra = extra.join('\n');
  if (!['blog', 'recherche', 'outside'].includes(meta.area)) meta.area = 'blog';
  if (!['de', 'en'].includes(meta.lang)) meta.lang = 'de';
  return { meta, body };
}
function flow(raw) {
  const inner = raw.trim().replace(/^\[/, '').replace(/\]$/, '');
  return inner.trim() === '' ? [] : inner.split(',').map(unq);
}

export function serialize(meta, body) {
  const out = ['---', `title: ${q(meta.title || '')}`];
  if (meta.slug) out.push(`slug: ${q(meta.slug)}`);
  out.push(`lang: ${meta.lang === 'en' ? 'en' : 'de'}`);
  if (meta.translation) out.push(`translation: ${q(meta.translation)}`);
  out.push(`area: ${['recherche', 'outside'].includes(meta.area) ? meta.area : 'blog'}`);
  if (meta.summary) out.push(`summary: ${JSON.stringify(meta.summary)}`);
  for (const k of ['topics', 'sources']) {
    if (meta[k]?.length) out.push(`${k}:`, ...meta[k].map((t) => `  - ${JSON.stringify(t)}`));
  }
  if (meta.ai_generated) out.push('ai_generated: true');
  if (meta.extra) out.push(meta.extra);
  out.push('---', '');
  return out.join('\n') + body.replace(/^\n+/, '');
}

export function slugify(s) {
  return s.toLowerCase().normalize('NFKD').replace(/[\u0300-\u036f]/g, '').replace(/ß/g, 'ss').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 80) || 'artikel';
}
