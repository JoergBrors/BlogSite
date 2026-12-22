// Liest JSON-Liste von HTML-Fragmenten (stdin), wandelt sie mit public/assets/js/editor-md.js in Markdown und gibt JSON zurück.
import { createRequire } from 'node:module';
const { toMarkdown } = createRequire(import.meta.url)('../../public/assets/js/editor-md.js');
const VOID = new Set(['br', 'hr', 'img', 'input']);
const ENT = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: '\u00a0' };
const dec = (s) => s.replace(/&(#x?[0-9a-f]+|[a-z]+);/gi, (m, e) => e[0] === '#' ? String.fromCodePoint(e[1].toLowerCase() === 'x' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10)) : (ENT[e] ?? m));
function parse(html) {
  const root = { t: 'root', a: {}, c: [] }, stack = [root];
  const re = /<(\/?)([a-z0-9]+)((?:\s+[a-z-]+(?:="[^"]*")?)*)\s*(\/?)>|([^<]+)/gi;
  let m;
  while ((m = re.exec(html))) {
    const top = stack[stack.length - 1];
    if (m[5] !== undefined) { top.c.push({ t: '#text', v: dec(m[5]) }); continue; }
    const tag = m[2].toLowerCase();
    if (m[1]) { const i = stack.map((n) => n.t).lastIndexOf(tag); if (i > 0) stack.length = i; continue; }
    const a = {};
    for (const x of m[3].matchAll(/([a-z-]+)(?:="([^"]*)")?/gi)) a[x[1]] = dec(x[2] ?? '');
    const n = { t: tag, a, c: [] };
    top.c.push(n);
    if (!VOID.has(tag) && !m[4]) stack.push(n);
  }
  return root.c;
}
let raw = '';
for await (const ch of process.stdin) raw += ch;
process.stdout.write(JSON.stringify(JSON.parse(raw).map((h) => toMarkdown(parse(h)))));
