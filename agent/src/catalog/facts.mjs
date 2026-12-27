// Deterministische Faktenextraktion (ADR-DATA-002): nur direkt aus dem Datensatz ableitbare Fakten, keine KI. Jeder Fakt trägt Herkunftsart „extracted“.
const MONTHS = 'January|February|March|April|May|June|July|August|September|October|November|December';
const MN = Object.fromEntries(MONTHS.split('|').map((m, i) => [m.toLowerCase(), i + 1]));
const CVE = /\bCVE-\d{4}-\d{4,7}\b/g;
const RETIRE = new RegExp(`\\b(?:retire[sd]?|retirement|deprecat\\w+|end of (?:support|life)|will be (?:removed|discontinued))\\b[^.\\n]{0,100}?(?:(\\d{1,2})\\s+(${MONTHS})\\s+(\\d{4})|(${MONTHS})\\s+(\\d{1,2}),?\\s+(\\d{4})|(\\d{4})-(\\d{2})-(\\d{2}))`, 'i');
const PRODUCT = /\b(macOS|iOS|iPadOS|watchOS|Windows Server|Windows|Kubernetes|PowerShell|\.NET|Node\.js|Python)\s+v?(\d{1,3}(?:\.\d{1,3}){0,2})\b/g;
const pad = (n) => String(n).padStart(2, '0');

/** @returns {{e:{t:string,n:string},p:string,v:string}[]} höchstens 10 Fakten je Datensatz */
export function extractFacts(rec) {
  const text = `${rec.title ?? ''}\n${rec.summary ?? ''}`; const out = []; const seen = new Set();
  const add = (t, n, p, v) => { const k = `${t}|${n}|${p}|${v}`; if (seen.has(k) || out.length >= 10 || !n || !v) return; seen.add(k); out.push({ e: { t, n: String(n).slice(0, 190) }, p, v: String(v).slice(0, 300) }); };
  for (const m of text.matchAll(CVE)) add('cve', m[0].toUpperCase(), 'referenced_by', rec.canonical_url || rec.title);
  const r = RETIRE.exec(text);
  if (r) {
    let y, mo, d;
    if (r[1]) { y = +r[3]; mo = MN[r[2].toLowerCase()]; d = +r[1]; } else if (r[4]) { y = +r[6]; mo = MN[r[4].toLowerCase()]; d = +r[5]; } else { y = +r[7]; mo = +r[8]; d = +r[9]; }
    if (y >= 2000 && y <= 2100 && mo >= 1 && mo <= 12 && d >= 1 && d <= 31) add('item', rec.title, 'retirement_date', `${y}-${pad(mo)}-${pad(d)}`);
  }
  for (const m of text.matchAll(PRODUCT)) add('product', m[1], 'version_mentioned', m[2]);
  return out;
}
