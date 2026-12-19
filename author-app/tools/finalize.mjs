// Nachbearbeitung des Builds (ADR-AUTHOR-APP-003): Subresource Integrity für alle Skripte/Stylesheets und
// staticwebapp.config.json mit strenger CSP. Verbindungsziele (connect-src) nur aus AUTHOR_APP_CONNECT_ORIGINS (https-Origins, kommagetrennt), sonst 'none'.
import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';

export function connectSrc(env = process.env.AUTHOR_APP_CONNECT_ORIGINS) {
  const list = String(env ?? '').split(',').map((s) => s.trim()).filter(Boolean);
  for (const o of list) { const u = new URL(o); if (u.origin !== o.replace(/\/$/, '') || (u.protocol !== 'https:' && !['127.0.0.1', 'localhost'].includes(u.hostname))) throw new Error('Ungültiger Connect-Origin: ' + o); }
  return list.length ? list.map((o) => new URL(o).origin).join(' ') : "'none'";
}
export const csp = (connect) => `default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; connect-src ${connect}; base-uri 'none'; form-action 'none'; frame-ancestors 'none'; manifest-src 'none'`;

export function addSri(html, read) {
  return html.replace(/<(script|link)\b([^>]*?)(src|href)="([^"#?:]+\.(?:js|css))"([^>]*)>/g, (m, tag, a, attr, file, b) => {
    if (m.includes('integrity=')) return m;
    return `<${tag}${a}${attr}="${file}"${b} integrity="sha384-${createHash('sha384').update(read(file)).digest('base64')}">`;
  });
}

export function finalize(dist = 'dist', env) {
  const p = `${dist}/index.html`;
  const html = addSri(readFileSync(p, 'utf8'), (f) => readFileSync(`${dist}/${f}`));
  writeFileSync(p, html);
  const headers = { 'Content-Security-Policy': csp(connectSrc(env)), 'X-Content-Type-Options': 'nosniff', 'Referrer-Policy': 'no-referrer', 'Cache-Control': 'no-store', 'Permissions-Policy': 'camera=(), microphone=(), geolocation=()', 'Cross-Origin-Opener-Policy': 'same-origin' };
  writeFileSync(`${dist}/staticwebapp.config.json`, JSON.stringify({ globalHeaders: headers, navigationFallback: { rewrite: '/index.html', exclude: ['/*.js', '/*.css'] }, responseOverrides: { 404: { rewrite: '/index.html' } } }, null, 2));
  return (html.match(/integrity="sha384-/g) ?? []).length;
}
