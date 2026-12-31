#!/usr/bin/env python3
"""Zeichnet echte öffentliche HTML-Seiten für die HTML-Extraktions-Suite auf (nur GET, generischer User-Agent, feste Wartezeit, keine Cookies/Zugangsdaten,
keine Umgehung von Challenges: Antworten wie 403/429 werden als solche gespeichert). Ausgabe nur unter artifacts/ (nicht im Git).
Aufruf: python tools/replay/record-html-suite.py"""
import hashlib, json, os, re, sys, time, urllib.request, urllib.error, datetime
OUT = 'artifacts/blogsite-production-replay/html-suite'
os.makedirs(OUT, exist_ok=True)
UA = 'BlogSite-ReplayRecorder/1.0 (test fixture capture; public sources only)'
STATIC = {
  'keycloak-release-notes': 'https://www.keycloak.org/docs/latest/release_notes/index.html',
  'keycloak-blog-list': 'https://www.keycloak.org/blog',
  'github-release-latest': 'https://github.com/keycloak/keycloak/releases/latest',
  'github-advisory': 'https://github.com/advisories/GHSA-4w3x-69m8-478c',
  'github-readme-commvault': 'https://github.com/Commvault/terraform-provider-commvault',
  'redhat-cve-page': 'https://access.redhat.com/security/cve/CVE-2026-11800',
  'nvd-ui-page': 'https://nvd.nist.gov/vuln/detail/CVE-2026-11800',
  'apple-support-108380': 'https://support.apple.com/en-us/108380',
  'apple-support-100100': 'https://support.apple.com/en-us/100100',
  'apple-dev-macos-notes': 'https://developer.apple.com/documentation/macos-release-notes',
  'mslearn-backup-overview': 'https://learn.microsoft.com/en-us/azure/backup/backup-overview',
  'commvault-docs-root': 'https://documentation.commvault.com/',
  'debian-security-list': 'https://www.debian.org/security/',
}
FEEDS = {'certfr': 'https://cert.cyber.gouv.fr/avis/feed/', 'certbund': 'https://wid.cert-bund.de/content/public/securityAdvisory/rss', 'certeu': 'https://cert.europa.eu/publications/security-advisories-rss',
         'msrc': 'https://api.msrc.microsoft.com/update-guide/rss', 'ubuntu-usn': 'https://ubuntu.com/security/notices/rss.xml'}
last = {}; manifest = []
def get(fid, url, role):
    host = re.match(r'https?://([^/]+)', url).group(1)
    w = 1.5 - (time.time() - last.get(host, 0))
    if w > 0: time.sleep(w)
    req = urllib.request.Request(url, headers={'User-Agent': UA, 'Accept': 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.5', 'Accept-Language': 'en'})
    status, body, hdr, final = 0, b'', {}, url
    try:
        with urllib.request.urlopen(req, timeout=40) as r: status, body, hdr, final = r.status, r.read(3_000_000), dict(r.headers), r.geturl()
    except urllib.error.HTTPError as e: status, body, hdr = e.code, e.read(300_000), dict(e.headers)
    except Exception as e: status, hdr = 0, {'error': type(e).__name__}
    last[host] = time.time()
    f = f'{fid}.html' if body[:200].lstrip().lower().startswith((b'<!doctype', b'<html')) or b'<html' in body[:2000].lower() else f'{fid}.txt'
    if body: open(os.path.join(OUT, f), 'wb').write(body)
    manifest.append({'id': fid, 'url': url, 'finalUrl': final, 'status': status, 'contentType': hdr.get('Content-Type', ''), 'bytes': len(body), 'sha256': hashlib.sha256(body).hexdigest() if body else None,
                     'file': f if body else None, 'role': role, 'fetchedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(), 'origin': 'recorded', 'synthetic': False})
    print(status, fid, len(body)); return body
for fid, u in STATIC.items(): get(fid, u, 'page')
for name, u in FEEDS.items():
    b = get('feed-' + name, u, 'feed').decode('utf8', 'ignore')
    m = re.search(r'<item>.*?<link>\s*(?:<!\[CDATA\[)?\s*(https://[^<\s\]]+)', b, re.S) or re.search(r'<entry>.*?<link[^>]+href="(https://[^"]+)"', b, re.S)
    if m: get('item-' + name, m.group(1), 'feed-item')
    else: print('kein Eintrag in', name)
json.dump({'recordedBy': 'tools/replay/record-html-suite.py', 'fixtures': manifest}, open(os.path.join(OUT, 'manifest.json'), 'w', encoding='utf8'), indent=1, ensure_ascii=False)
