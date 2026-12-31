// Deep Link Fetcher (ADR-CATALOG-015): ruft eine Referenz nur gemäß Link-Richtlinie des Catalogs ab (Hosts/Pfade/Typen/Größe). Jede Weiterleitung wird erneut gegen die Hostliste geprüft (safeFetch).
import { createHash } from 'node:crypto';
import { governedFetch } from '../gateway/fetch-governor.mjs';
import { htmlToDoc, textToDoc, jsonToDoc, contentKind } from './extract.mjs';
import { extractFacts } from './facts.mjs';
import { classifyPage } from './enrich/extractors.mjs';

/** @returns {Promise<{code:string, doc?:{url,title,type,hash,sections,facts}}>} Codes: ok, invalid, host_not_allowed, path_not_allowed, type_not_allowed, blocked, too_large, network, http_<n>, format */
export async function fetchReference(url, policy, { fetchImpl, resolve } = {}) {
  let u; try { u = new URL(url); } catch { return { code: 'invalid' }; }
  if (u.protocol !== 'https:' || u.username || u.password) return { code: 'invalid' };
  if (!(policy?.enabled && (policy.hosts ?? []).includes(u.hostname.toLowerCase()))) return { code: 'host_not_allowed' };
  if ((policy.paths ?? []).length && !policy.paths.some((p) => u.pathname.startsWith(p))) return { code: 'path_not_allowed' };
  let r;
  try { r = await governedFetch(u.href, { purpose: 'deeplink', allowHosts: policy.hosts, resolve, fetchImpl, timeoutMs: 15000, maxBytes: policy.maxBytes ?? 1_000_000, headers: { accept: 'text/html,application/json,text/plain,text/markdown' } }); }
  catch (e) { return { code: e?.code === 'robots_disallowed' ? 'robots_disallowed' : /Erlaubnisliste|gesperrt|Nur HTTPS|Zugangsdaten/.test(String(e.message)) ? 'blocked' : /zu groß/i.test(String(e.message)) ? 'too_large' : 'network' }; }
  if (r.status >= 400) return { code: `http_${r.status}` };
  const type = contentKind(r.headers?.get?.('content-type')); // PDF und andere Typen: nicht unterstützt (offen)
  if (!type || !(policy.types ?? ['html', 'json', 'text']).includes(type)) return { code: 'type_not_allowed' };
  const d = type === 'html' ? htmlToDoc(r.text) : type === 'json' ? jsonToDoc(r.text) : textToDoc(r.text, type === 'markdown');
  if (!d || !d.sections.length) return { code: 'format' };
  if (type === 'html') { const cls = classifyPage(r.text, d.sections.map((x) => `${x.h} ${x.t}`).join('\n'), d.title, /"@type"\s*:\s*"(News)?Article"/i.test(r.text)); if (cls) return { code: cls }; } // JS-Hülle, Anmeldung, Challenge, Einwilligung: nie als Dokument ablegen (F-24)
  const facts = extractFacts({ title: d.title, summary: d.sections.slice(0, 8).map((s) => s.t).join('\n').slice(0, 6000), canonical_url: u.href });
  return { code: 'ok', doc: { url: u.href, title: d.title, type, hash: createHash('sha256').update(r.text).digest('hex'), sections: d.sections, facts } };
}
