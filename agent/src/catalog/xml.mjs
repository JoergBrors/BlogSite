// Minimaler, sicherer XML-Parser für RSS/Atom/OPML (ADR-CATALOG-003): keine DTD, keine Entitäten-Definitionen, keine externen Ressourcen.
// DOCTYPE/ENTITY werden abgelehnt (XXE, Billion Laughs); nur die fünf Standard- und numerische Entitäten werden aufgelöst.
const MAX_DEPTH = 40, MAX_NODES = 60_000;

export function decodeEntities(s) {
  return String(s).replace(/&(#x[0-9a-fA-F]{1,6}|#[0-9]{1,7}|amp|lt|gt|quot|apos);/g, (m, e) => {
    if (e === 'amp') return '&'; if (e === 'lt') return '<'; if (e === 'gt') return '>'; if (e === 'quot') return '"'; if (e === 'apos') return "'";
    const cp = e[1] === 'x' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10);
    return cp > 0 && cp <= 0x10ffff && !(cp >= 0xd800 && cp <= 0xdfff) ? String.fromCodePoint(cp) : '';
  });
}

/** @returns {{name:string, attrs:Record<string,string>, children:any[], text:string}} Wurzelelement */
export function parseXml(xml) {
  const src = String(xml);
  if (/<!DOCTYPE|<!ENTITY/i.test(src)) throw Object.assign(new Error('DOCTYPE/ENTITY nicht erlaubt'), { code: 'xml_unsafe' });
  const re = /<!--[\s\S]*?-->|<!\[CDATA\[([\s\S]*?)\]\]>|<\?[\s\S]*?\?>|<\/([^\s>]+)\s*>|<([^\s/>!?]+)((?:\s+[^\s=>/]+\s*=\s*(?:"[^"]*"|'[^']*'))*)\s*(\/?)>|([^<]+)/g;
  const root = { name: '#root', attrs: {}, children: [], text: '' }; const stack = [root]; let nodes = 0, m;
  while ((m = re.exec(src))) {
    const cur = stack[stack.length - 1];
    if (m[1] !== undefined) { cur.text += m[1]; continue; }
    if (m[2] !== undefined) { if (stack.length > 1 && cur.name === m[2]) stack.pop(); else throw Object.assign(new Error('XML nicht wohlgeformt'), { code: 'xml_invalid' }); continue; }
    if (m[3] !== undefined) {
      if (++nodes > MAX_NODES || stack.length > MAX_DEPTH) throw Object.assign(new Error('XML zu komplex'), { code: 'xml_too_big' });
      const attrs = {}; for (const a of m[4].matchAll(/([^\s=]+)\s*=\s*(?:"([^"]*)"|'([^']*)')/g)) attrs[a[1]] = decodeEntities(a[2] ?? a[3]);
      const el = { name: m[3], attrs, children: [], text: '' }; cur.children.push(el); if (m[5] !== '/') stack.push(el); continue;
    }
    if (m[6] !== undefined) cur.text += decodeEntities(m[6]);
  }
  if (stack.length !== 1 || !root.children.length) throw Object.assign(new Error('XML nicht wohlgeformt'), { code: 'xml_invalid' });
  return root.children[0];
}
export const child = (el, name) => el.children.find((c) => c.name === name);
export const childrenOf = (el, name) => el.children.filter((c) => c.name === name);
