// Kapitelwissen und Delta (ADR-AI-011, Stufe 1): bisheriger Artikel → Kapitel, deterministische Zuordnung neuer Einträge, Teil-Update und verlustfreies Zusammensetzen.
// Alles läuft lokal auf dem Agent; der Artikeltext liegt wie bisher nur im lokalen Arbeitsstand (meta). Keine KI, keine Pakete, keine Persistenz außerhalb dieses Arbeitsstands.
import { createHash } from 'node:crypto';

export const DELTA_MIN_CHARS = 8000;   // darunter lohnt sich Delta nicht
export const DELTA_FULL_EVERY = 10;    // jeder 10. Lauf ist ein Vollupdate
export const DELTA_PROMPT_VERSION = 1; // Änderung der Anweisungen ⇒ Vollupdate
const NOTICE = /\n---\n\*\*Quellen- und Lizenzhinweise\*\*[\s\S]*$/;
const CLOSING = /^(fazit|ausblick|zusammenfassung|schluss|empfehlung|handlungsempfehlung|conclusion|summary|outlook)\b/i;
const CVE = /CVE-\d{4}-\d{4,7}/gi;
const STOP = new Set(['dass', 'eine', 'einen', 'einer', 'wird', 'sind', 'oder', 'auch', 'nicht', 'nach', 'über', 'sowie', 'diese', 'dieser', 'wurde', 'werden', 'with', 'from', 'that', 'this', 'have', 'been', 'neue', 'neuen', 'security', 'update', 'updates']);

const sha = (s) => createHash('sha256').update(s).digest('hex').slice(0, 16);
const slug = (t) => String(t).toLowerCase().normalize('NFKD').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 24) || 'abschnitt';

/** Kennungen, die nach einem Teil-Update nicht verloren gehen dürfen: CVE-Nummern (Großschreibung vereinheitlicht). */
export const guardIds = (text) => [...new Set(String(text ?? '').match(CVE)?.map((c) => c.toUpperCase()) ?? [])];

/**
 * Zerlegt den Artikel nach H2-Überschriften (Codeblöcke werden respektiert).
 * @returns {{head:string, chapters:{id:string,title:string,text:string,hash:string,closing:boolean}[]}|null} head = alles vor dem ersten Kapitel (Frontmatter, Titel, Einleitung); null bei unbrauchbarer Struktur
 */
export function splitArticle(markdown) {
  const md = String(markdown ?? '').replace(/\r\n?/g, '\n').replace(NOTICE, '').trimEnd();
  const lines = md.split('\n'); let fence = false; const starts = [];
  lines.forEach((l, i) => { if (/^```/.test(l)) fence = !fence; else if (!fence && /^## +\S/.test(l)) starts.push(i); });
  if (starts.length < 3) return null; // zu wenig Struktur für ein Teil-Update
  const head = lines.slice(0, starts[0]).join('\n');
  const used = new Set(); const chapters = [];
  starts.forEach((s, k) => {
    const text = lines.slice(s, starts[k + 1] ?? lines.length).join('\n').trimEnd();
    const title = lines[s].replace(/^## +/, '').trim();
    let id = `k${k + 1}-${slug(title)}`; while (used.has(id)) id += 'x'; used.add(id);
    chapters.push({ id, title, text, hash: sha(text), closing: false });
  });
  const last = chapters[chapters.length - 1]; if (CLOSING.test(last.title)) last.closing = true;
  return { head, chapters };
}

/** Setzt Kopf und Kapitel wieder zusammen (Umkehrung von splitArticle bis auf nachgestellte Leerzeilen). */
export const joinArticle = ({ head, chapters }) => `${head.trimEnd()}\n\n${chapters.map((c) => c.text.trimEnd()).join('\n\n')}\n`;

const words = (s) => String(s ?? '').toLowerCase().match(/[a-zäöüß0-9][a-zäöüß0-9.+-]{3,}/g)?.filter((w) => !STOP.has(w)) ?? [];
/** Begriffe eines Catalog-Eintrags für die Zuordnung: Kennungen zuerst, dann Hersteller, Produkte und Titelwörter. */
export function keysOf(item) {
  const ids = [...new Set(`${item.external_id ?? ''} ${item.title ?? ''} ${item.summary ?? ''}`.match(CVE)?.map((c) => c.toLowerCase()) ?? [])];
  const soft = [...new Set([...words(item.vendor), ...(Array.isArray(item.products) ? item.products : String(item.products ?? '').split(',')).flatMap(words), ...words(item.title)])];
  return { ids, soft };
}

/**
 * Ordnet jeden Eintrag dem am besten passenden Kapitel zu (Kennung = 5 Punkte, übrige Begriffe = 1 Punkt, Titeltreffer zählen doppelt).
 * @returns {{affected:Set<string>, assigned:Map<string,object[]>, unassigned:object[]}}
 */
export function assignItems(split, items) {
  const hay = split.chapters.map((c) => ({ id: c.id, text: c.text.toLowerCase(), title: c.title.toLowerCase() }));
  const assigned = new Map(); const unassigned = []; const affected = new Set();
  for (const it of items) {
    const k = keysOf(it); let best = null, bestScore = 0;
    for (const h of hay) {
      let sc = 0; for (const id of k.ids) if (h.text.includes(id)) sc += 5;
      for (const w of k.soft) if (h.text.includes(w)) sc += h.title.includes(w) ? 2 : 1;
      if (sc > bestScore) { best = h.id; bestScore = sc; }
    }
    if (best && bestScore >= 2) { affected.add(best); (assigned.get(best) ?? assigned.set(best, []).get(best)).push(it); } else unassigned.push(it);
  }
  return { affected, assigned, unassigned };
}

/** Entscheidung Vollupdate oder Delta; liefert immer einen Grund (für das Debug-Protokoll). */
export function decideDelta({ rs, previous, prevState, version, periodIsSinceLast = true, chaptered = false }) {
  if (rs?.contextDelta !== 'auto') return { delta: false, reason: 'off' };
  if (!previous) return { delta: false, reason: 'kein_vorheriger_artikel' };
  if (chaptered) return { delta: false, reason: 'kapitelweise_erzeugung' };
  if (!periodIsSinceLast) return { delta: false, reason: 'fester_zeitraum' };
  if (String(previous).length < DELTA_MIN_CHARS) return { delta: false, reason: 'artikel_zu_klein' };
  if ((prevState?.deltaVer ?? null) !== version) return { delta: false, reason: 'version_geaendert' };
  if ((prevState?.deltaRuns ?? DELTA_FULL_EVERY) >= DELTA_FULL_EVERY - 1) return { delta: false, reason: 'takt_vollupdate' };
  return { delta: true, reason: 'auto' };
}

/** Version über alles, was die Zuordnung der Ausgabe verändern kann (Anweisungen, Anbieter, Modell, Tiefe). */
export const deltaVersion = (def) => sha(JSON.stringify([DELTA_PROMPT_VERSION, def?.provider ?? '', def?.model ?? '', def?.research?.depth ?? '', def?.research?.contextFormat ?? '']));

/**
 * Baut den Teil-Kontext: Kopf (Titel/Einleitung) und Schlusskapitel vollständig, betroffene Kapitel vollständig, alle übrigen als Ein-Zeilen-Index.
 * Gibt null zurück, wenn die Zuordnung zu unsicher ist (zu viele Einträge ohne Kapitel oder fast alle Kapitel betroffen) ⇒ Vollupdate.
 */
export function planDelta(previous, items) {
  const split = splitArticle(previous); if (!split) return { ok: false, reason: 'struktur' };
  const a = assignItems(split, items);
  if (items.length && a.unassigned.length / items.length > 0.3) return { ok: false, reason: 'zuordnung_unsicher', unassigned: a.unassigned.length };
  const send = new Set([...a.affected, ...split.chapters.filter((c) => c.closing).map((c) => c.id)]);
  if (send.size > Math.ceil(split.chapters.length * 0.6)) return { ok: false, reason: 'zu_viele_betroffen' };
  const first = (t) => t.split('\n').slice(1).join(' ').replace(/\s+/g, ' ').trim().slice(0, 110);
  const block = [split.head.trimEnd(), ...split.chapters.map((c) => send.has(c.id) ? `<<<KAPITEL ${c.id}>>>\n${c.text}\n<<<ENDE>>>` : `[${c.id}] ${c.title} – ${first(c.text)}`)].join('\n\n');
  const full = joinArticle(split).length;
  return { ok: true, split, send, block, assigned: a.assigned, unassigned: a.unassigned, saved: Math.max(0, full - block.length), chapters: split.chapters.length };
}

export const DELTA_INSTRUCTIONS = (plan) => `\n\n# Aktualisierung (Teil-Update)\nDer bisherige Artikel liegt als Datenblock „artikel:“ nur teilweise vor: Kapitel zwischen <<<KAPITEL id>>> und <<<ENDE>>> sind vollständig, die übrigen stehen als Index in eckigen Klammern. Arbeite die neuen Einträge der Wissensbasis NUR in die vollständig gelieferten Kapitel ein (${[...plan.send].join(', ')}).\nAntwortformat (strikt): Gib NUR diese Kapitel zurück, jedes in der Form\n=== KAPITEL <id> ===\n## Überschrift\nText …\nKeine weiteren Kapitel, keine Einleitung, kein Kommentar. IDs und Reihenfolge nicht ändern, keine Kapitel hinzufügen oder löschen. Behalte weiterhin gültige Aussagen und alle Kennungen (z. B. CVE-Nummern) der Kapitel; Einträge ohne passendes Kapitel gehören ins Schlusskapitel.`;

/**
 * Setzt die Antwort des Modells in den bisherigen Artikel ein.
 * @returns {{ok:true,text:string,replaced:string[]}|{ok:false,reason:string}} bei ok:false muss der Lauf als Vollupdate wiederholt werden
 */
export function mergeDelta(plan, modelText) {
  const raw = String(modelText ?? '').replace(/\r\n?/g, '\n');
  const parts = raw.split(/^=== KAPITEL ([a-z0-9-]{1,40}) ===[ \t]*$/m); // [vor, id, text, id, text …]
  if (parts.length < 3 || parts[0].trim() !== '') return { ok: false, reason: 'format' };
  const got = new Map();
  for (let i = 1; i < parts.length; i += 2) {
    const id = parts[i], text = parts[i + 1].replace(/^\n+/, '').trimEnd();
    if (!plan.send.has(id) || got.has(id) || !/^## +\S/.test(text)) return { ok: false, reason: 'unerwartetes_kapitel' };
    got.set(id, text);
  }
  if (got.size !== plan.send.size) return { ok: false, reason: 'kapitel_fehlt' };
  const chapters = plan.split.chapters.map((c) => (got.has(c.id) ? { ...c, text: got.get(c.id) } : c));
  const old = guardIds(joinArticle(plan.split)); const now = new Set(guardIds(chapters.map((c) => c.text).join('\n') + plan.split.head));
  if (old.some((i) => !now.has(i))) return { ok: false, reason: 'kennung_verloren' };
  for (const [id, text] of got) { if (text.length < 0.4 * plan.split.chapters.find((c) => c.id === id).text.length) return { ok: false, reason: 'kapitel_zu_kurz' }; }
  return { ok: true, text: joinArticle({ head: plan.split.head, chapters }), replaced: [...got.keys()] };
}

/**
 * Wertet die Antwort eines Teil-Updates aus: gültig ⇒ zusammengesetzter Artikel, sonst genau EIN Vollupdate über runFull (nie eine Schleife).
 * Kosten beider Aufrufe werden addiert; ist eine Zahl unbekannt, bleibt der Gesamtbetrag unbekannt (nie 0).
 * @param {{plan:{delta:object}, out:{text:string,costCents?:number}, runFull:()=>Promise<{text:string,costCents?:number}>}} p
 * @returns {Promise<{out:object, fallback:string|null, replaced?:string[]}>}
 */
export async function finishDelta({ plan, out, runFull }) {
  const m = mergeDelta(plan.delta, out?.text);
  if (m.ok) return { out: { ...out, text: m.text, deltaUsed: true }, fallback: null, replaced: m.replaced };
  const again = await runFull();
  const c1 = out?.costCents, c2 = again?.costCents; const known = Number.isInteger(c1) && c1 >= 0 && Number.isInteger(c2) && c2 >= 0;
  return { out: { ...again, costCents: known ? c1 + c2 : undefined }, fallback: m.reason };
}
