// Gemeinsamer Transport-Diagnosekern (P0 Transport & Quality): deterministisch, keine KI, keine Geheimnisse.
// Klassifiziert Netzwerkfehler in strukturierte Codes mit Stufe, Wiederholbarkeit, bereinigter Ursachenkette und Handlungsempfehlung.

/** Revision des gemeinsamen Transports (Berichte nennen sie als Adapterversion). */
export const TRANSPORT_REV = '2027-01-01-1';

/** Code → Stufe, Wiederholbarkeit, Empfehlung. Sicherheitsverletzungen sind nie wiederholbar. */
export const TRANSPORT_CODES = Object.freeze({
  dns_failure: { stage: 'dns', retryable: true, hint: 'DNS-Auflösung des Hosts prüfen (Resolver der Runtime, Schreibweise des Hosts).' },
  tcp_refused: { stage: 'tcp', retryable: true, hint: 'Verbindung verweigert: Port/Host prüfen, Firewall der Runtime.' },
  tcp_unreachable: { stage: 'tcp', retryable: true, hint: 'Ziel nicht erreichbar (Route/IPv6-only?): Netzanbindung der Runtime prüfen.' },
  tcp_reset: { stage: 'tcp', retryable: true, hint: 'Verbindung vom Server abgebrochen: später erneut versuchen.' },
  tls_failure: { stage: 'tls', retryable: false, hint: 'TLS-Zertifikat/Handshake schlägt fehl: Zertifikatskette und Hostnamen prüfen; nie deaktivieren.' },
  timeout: { stage: 'timeout', retryable: true, hint: 'Zeitüberschreitung: Zeitlimit der Quelle oder Erreichbarkeit prüfen.' },
  ssrf_blocked: { stage: 'security', retryable: false, hint: 'Zieladresse ist privat/lokal/Metadaten und wird absichtlich gesperrt.' },
  host_not_allowed: { stage: 'security', retryable: false, hint: 'Host steht nicht in der Erlaubnisliste (allowedHosts) der Regel/Quelle.' },
  invalid_url: { stage: 'security', retryable: false, hint: 'Nur https ohne Zugangsdaten in der URL; Adresse korrigieren.' },
  robots_disallowed: { stage: 'security', retryable: false, hint: 'robots.txt verbietet den Abruf oder ist nicht erreichbar.' },
  too_many_redirects: { stage: 'redirect', retryable: false, hint: 'Weiterleitungsschleife oder zu viele Weiterleitungen: Ziel-URL direkt eintragen.' },
  too_large: { stage: 'size', retryable: false, hint: 'Antwort größer als das Limit: Abfrage einschränken (z. B. per_page/_fields) oder Limit bewusst anheben.' },
  decode_failed: { stage: 'content', retryable: false, hint: 'Antwort nicht lesbar (Kompression/Zeichensatz).' },
  type_not_allowed: { stage: 'content', retryable: false, hint: 'Inhaltstyp nicht erlaubt: allowedContentTypes prüfen.' },
  empty_response: { stage: 'content', retryable: true, hint: 'Leere Antwort (0 Byte): Quelle prüfen, später erneut versuchen.' },
  rate_limited: { stage: 'http', retryable: true, hint: 'Rate Limit: Wartezeit des Servers abwarten.' },
  http_5xx: { stage: 'http', retryable: true, hint: 'Serverfehler der Quelle: später erneut versuchen.' },
  http_4xx: { stage: 'http', retryable: false, hint: 'Client-Fehler (Adresse/Rechte prüfen).' },
  transport_unavailable: { stage: 'internal', retryable: false, hint: 'Interner Transportfehler der Runtime (kein Quellfehler): Runtime-Version prüfen und Lauf wiederholen.' },
  budget_exhausted: { stage: 'budget', retryable: false, hint: 'Request- oder Zeitbudget des Laufs ausgeschöpft: Budget erhöhen oder Quellen reduzieren.' },
  network: { stage: 'tcp', retryable: true, hint: 'Netzwerkfehler ohne genauere Angabe.' },
});

const SEC = (s) => String(s ?? '').replace(/https?:\/\/[^\s)'"]+/gi, (m) => { try { const u = new URL(m); return `${u.origin}${u.pathname}`; } catch { return '[url]'; } }).replace(/(bearer|token|key|secret|password|authorization)[=:\s]+\S+/gi, '$1=[redacted]').slice(0, 160);

/** Ursachenkette (max. 4 Glieder) ohne Query-Parameter, Tokens und Stacktraces. */
export function causeChain(e) {
  const out = []; let c = e;
  for (let i = 0; c && i < 4; i++, c = c.cause) out.push({ name: String(c.name ?? 'Error').slice(0, 40), ...(c.code ? { code: String(c.code).slice(0, 40) } : {}), message: SEC(c.message) });
  return out;
}

/** @returns {{code:string, stage:string, retryable:boolean, hint:string, causes:object[], errno?:string}} */
export function classifyError(e) {
  if (e?.tcode && TRANSPORT_CODES[e.tcode]) return { code: e.tcode, ...TRANSPORT_CODES[e.tcode], causes: causeChain(e) };
  const codes = []; for (let c = e, i = 0; c && i < 4; i++, c = c.cause) { if (c.code) codes.push(String(c.code)); }
  const m = `${e?.message ?? ''}`; let code = 'network';
  if (e?.code === 'robots_disallowed') code = 'robots_disallowed';
  else if (/Erlaubnisliste/.test(m)) code = 'host_not_allowed';
  else if (/gesperrt|privat\/lokal/.test(m)) code = 'ssrf_blocked';
  else if (/Nur HTTPS|Zugangsdaten|Ungültige URL/.test(m)) code = 'invalid_url';
  else if (/Umleitungen/.test(m)) code = 'too_many_redirects';
  else if (/zu groß|too large/i.test(m)) code = 'too_large';
  else if (/Kompression/.test(m)) code = 'decode_failed';
  else if (/nicht auflösbar/.test(m) || codes.some((x) => /^(ENOTFOUND|EAI_AGAIN|EAI_NONAME|EAI_FAIL)$/.test(x))) code = 'dns_failure';
  else if (codes.some((x) => /^(ETIMEDOUT|ABORT_ERR|UND_ERR_CONNECT_TIMEOUT|UND_ERR_HEADERS_TIMEOUT)$/.test(x)) || /^(TimeoutError|AbortError)$/.test(e?.name) || /timed? ?out|aborted/i.test(m)) code = 'timeout';
  else if (codes.some((x) => /CERT|TLS|SSL|UNABLE_TO_VERIFY|SELF_SIGNED|HOSTNAME_MISMATCH/i.test(x)) || /certificate|handshake|ssl|tls/i.test(m)) code = 'tls_failure';
  else if (codes.some((x) => x === 'ECONNREFUSED')) code = 'tcp_refused';
  else if (codes.some((x) => /^(EHOSTUNREACH|ENETUNREACH|EADDRNOTAVAIL)$/.test(x))) code = 'tcp_unreachable';
  else if (codes.some((x) => /^(ECONNRESET|EPIPE|UND_ERR_SOCKET)$/.test(x))) code = 'tcp_reset';
  else if (e instanceof TypeError && /is not a function|undefined/.test(m)) code = 'transport_unavailable';
  return { code, ...TRANSPORT_CODES[code], causes: causeChain(e), ...(codes[0] ? { errno: codes[0] } : {}) };
}

/** HTTP-Status → Transportcode (nur Fehlerstatus). */
export const httpCode = (status) => (status === 429 ? 'rate_limited' : status >= 500 ? 'http_5xx' : status >= 400 ? 'http_4xx' : null);

/** Bereinigtes Diagnoseobjekt für MCP/Cockpit: keine Query-Parameter, keine Header, keine Geheimnisse. */
export function diagnose({ url, classified, status = null, bytes = 0, ms = 0, attempts = 1, agentVersion = null } = {}) {
  let target = null; try { const u = new URL(url); target = `${u.origin}${u.pathname}${u.search ? '?…' : ''}`; } catch { target = null; }
  const c = classified ?? { code: 'network', ...TRANSPORT_CODES.network, causes: [] };
  return { code: c.code, stage: c.stage, retryable: c.retryable, hint: c.hint, causes: c.causes ?? [], status, bytes, ms, attempts, target, ...(agentVersion ? { runtimeVersion: agentVersion } : {}) };
}
