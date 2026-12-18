// Eigenständiger HTML-Export aus dem gerenderten Editor-DOM. Allowlist statt Blocklist: nur bekannte Elemente/Attribute,
// keine Skripte, keine Event-Handler, Bilder als data:-URI, keine externen Ressourcen (CSP im Dokument). HTML wird nicht importiert.
const TAGS = new Set('h1 h2 h3 h4 h5 h6 p br hr ul ol li blockquote pre code em strong del a table thead tbody tr th td img figure figcaption'.split(' '));
const ATTR = { a: ['href'], img: ['src', 'alt'], th: ['align'], td: ['align'], ol: ['start'] };
const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

export function safeHref(h) { try { const u = new URL(h, 'https://x.invalid/'); return /^https?:$/.test(u.protocol) && /^https?:/i.test(h) ? h : null; } catch { return null; } }

export function serializeNode(n, media) {
  if (n.nodeType === 3) return esc(n.nodeValue);
  if (n.nodeType !== 1) return '';
  const tag = n.localName;
  if (tag === 'img') {
    const p = n.getAttribute('data-path') || n.getAttribute('src') || '';
    const m = media.find((x) => x.path === p);
    if (!m) return '';
    return `<img src="data:${esc(m.mime)};base64,${m.data}" alt="${esc(n.getAttribute('alt') || m.alt || '')}">`;
  }
  const inner = [...n.childNodes].map((c) => serializeNode(c, media)).join('');
  if (!TAGS.has(tag)) return inner; // unbekanntes Element (Editor-Hüllen): nur Inhalt
  const attrs = (ATTR[tag] || []).map((a) => {
    let v = n.getAttribute(a); if (v == null) return '';
    if (a === 'href') { v = safeHref(v); if (!v) return ''; }
    return ` ${a}="${esc(v)}"`;
  }).join('');
  if (['br', 'hr'].includes(tag)) return `<${tag}>`;
  return `<${tag}${attrs}>${inner}</${tag}>`;
}

export function buildHtml(root, title, media) {
  const body = [...root.childNodes].map((c) => serializeNode(c, media)).join('\n');
  return `<!DOCTYPE html>
<html lang="de"><head><meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:; style-src 'unsafe-inline'">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>${esc(title)}</title>
<style>body{font:17px/1.7 system-ui,sans-serif;max-width:72ch;margin:2rem auto;padding:0 1rem;color:#1d1d1f}img{max-width:100%;height:auto}pre{overflow:auto;padding:1rem;background:#f4f4f6}table{border-collapse:collapse;display:block;overflow-x:auto}td,th{border:1px solid #ccc;padding:.3rem .6rem}blockquote{margin-left:0;padding-left:1rem;border-left:3px solid #ccc}</style>
</head><body><article><h1>${esc(title)}</h1>
${body}
</article></body></html>
`;
}
