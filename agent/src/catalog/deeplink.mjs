// Deep Link Fetcher (ADR-CATALOG-015): ruft eine Referenz nur gemäß Link-Richtlinie des Catalogs ab (Hosts/Pfade/Typen/Größe). Jede Weiterleitung wird erneut gegen die Hostliste geprüft (safeFetch).
import { createHash } from 'node:crypto';
import { governedFetch } from '../gateway/fetch-governor.mjs';
import { htmlToDoc, textToDoc, jsonToDoc, contentKind } from './extract.mjs';
import { extractFacts } from './facts.mjs';
import { classifyPage } from './enrich/extractors.mjs';

const TRACKING = /^(utm_[a-z]+|fbclid|gclid|mc_eid|mc_cid|ref_src)$/i;
/** Einheitliche Normalisierung für Link-Kandidaten: nur https ohne Zugangsdaten, ohne Fragment und Tracking-Parameter. Gleiche Regel im Worker, im Dry-Run und vor dem Abruf (sonst gelten Duplikate als verschiedene Dokumente). @returns {string|null} */
export function normalizeLink(raw) {
  let u; try { u = new URL(String(raw).trim()); } catch { return null; }
  if (u.protocol !== 'https:' || u.username || u.password || !u.hostname) return null;
  u.hash = ''; for (const k of [...u.searchParams.keys()]) if (TRACKING.test(k)) u.searchParams.delete(k);
  u.hostname = u.hostname.replace(/\.$/, '').toLowerCase();
  return u.href;
}

/** Hash der Link-Richtlinie (Hosts, Pfade, Typen, Grenzen): Änderungen machen gespeicherte Abrufergebnisse ungültig (Cache-Invalidierung). */
export function linkPolicyHash(p) {
  const s = (a) => [...(a ?? [])].map(String).sort();
  return createHash('sha256').update(JSON.stringify({ e: p?.enabled === true, h: s(p?.hosts), p: s(p?.paths), t: s(p?.types ?? ['html', 'json', 'text']), l: p?.maxLinks ?? 2, b: p?.maxBytes ?? 1_000_000 })).digest('hex').slice(0, 12);
}

/** Prüfung einer Adresse gegen die Richtlinie – dieselbe Regel wie serverseitig (Host exakt, Pfad als Präfix; leere Pfadliste = alle Pfade). @returns {string|null} Fehlercode oder null */
export function policyCheck(policy, url) {
  let u; try { u = new URL(url); } catch { return 'invalid'; }
  if (u.protocol !== 'https:' || u.username || u.password) return 'invalid';
  if (!(policy?.enabled && (policy.hosts ?? []).includes(u.hostname.toLowerCase()))) return 'host_not_allowed';
  if ((policy.paths ?? []).length && !policy.paths.some((p) => u.pathname.startsWith(p))) return 'path_not_allowed';
  return null;
}

/**
 * Link-Kandidaten eines Datensatzes wählen: zuerst normalisieren und gegen die Richtlinie prüfen, erst danach auf maxLinks begrenzen
 * (sonst verbrauchen Seitenrahmen-Links fremder Hosts die Grenze und es bleibt kein zulässiger Link übrig).
 * @param {object} policy @param {string[]} urls in Prioritätsreihenfolge (canonical_url, Belege, Anreicherungs-Referenzen) @param {{excludeUrl?:string}} [o]
 * @returns {{eligible:string[], skipped:Record<string,number>, candidates:number}}
 */
export function selectLinks(policy, urls, o = {}) {
  const skipped = {}; const seen = new Set(); const eligible = []; const bump = (k) => { skipped[k] = (skipped[k] ?? 0) + 1; }; let candidates = 0;
  for (const raw of urls ?? []) {
    if (typeof raw !== 'string') continue; candidates++;
    const n = normalizeLink(raw); if (!n) { bump('invalid'); continue; }
    if (seen.has(n)) { bump('duplicate'); continue; } seen.add(n);
    const c = policyCheck(policy, n); if (c) { bump(c); continue; }
    if (eligible.length >= (policy.maxLinks ?? 2)) { bump('limit'); continue; }
    eligible.push(n);
  }
  return { eligible, skipped, candidates };
}

/** @returns {Promise<{code:string, doc?:{url,title,type,hash,sections,facts}}>} Codes: ok, invalid, host_not_allowed, path_not_allowed, type_not_allowed, blocked, too_large, network, http_<n>, format */
export async function fetchReference(url, policy, { fetchImpl, resolve, observe, gate, purpose } = {}) {
  const bad = policyCheck(policy, url); if (bad) return { code: bad };
  const u = new URL(url); let r;
  try { r = await governedFetch(u.href, { purpose: purpose ?? 'deeplink', allowHosts: policy.hosts, resolve, fetchImpl, ...(observe ? { observe } : {}), ...(gate ? { gate } : {}), timeoutMs: 15000, maxBytes: policy.maxBytes ?? 1_000_000, headers: { accept: 'text/html,application/json,text/plain,text/markdown' } }); }
  catch (e) { return { code: e?.fixture || /fixture_missing/.test(String(e?.message)) ? 'fixture_missing' : e?.code === 'robots_disallowed' ? 'robots_disallowed' : /Erlaubnisliste|gesperrt|Nur HTTPS|Zugangsdaten/.test(String(e.message)) ? 'blocked' : /zu groß/i.test(String(e.message)) ? 'too_large' : 'network' }; }
  if (r.status >= 400) return { code: `http_${r.status}` };
  const type = contentKind(r.headers?.get?.('content-type')); // PDF und andere Typen: nicht unterstützt (offen)
  if (!type || !(policy.types ?? ['html', 'json', 'text']).includes(type)) return { code: 'type_not_allowed' };
  const d = type === 'html' ? htmlToDoc(r.text) : type === 'json' ? jsonToDoc(r.text) : textToDoc(r.text, type === 'markdown');
  if (!d || !d.sections.length) return { code: 'format' };
  if (type === 'html') { const cls = classifyPage(r.text, d.sections.map((x) => `${x.h} ${x.t}`).join('\n'), d.title, /"@type"\s*:\s*"(News)?Article"/i.test(r.text)); if (cls) return { code: cls }; } // JS-Hülle, Anmeldung, Challenge, Einwilligung: nie als Dokument ablegen (F-24)
  const facts = extractFacts({ title: d.title, summary: d.sections.slice(0, 8).map((s) => s.t).join('\n').slice(0, 6000), canonical_url: u.href });
  return { code: 'ok', doc: { url: u.href, title: d.title, type, hash: createHash('sha256').update(r.text).digest('hex'), sections: d.sections, facts } };
}
