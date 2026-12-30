#!/usr/bin/env python3
"""Zeichnet echte HTTP-Antworten öffentlicher Quellen für den Production-Replay auf (Modus B, ADR-CATALOG-029-Testplan).
Nur GET, ohne Zugangsdaten/Cookies, feste Wartezeiten je Host (NVD 7 s), generischer User-Agent. Ausgabe nur unter artifacts/ (nicht im Git).
Aufruf: python tools/replay/record-fixtures.py [--out DIR]"""
import hashlib, json, os, sys, time, urllib.request, urllib.error, datetime, re

OUT = sys.argv[sys.argv.index('--out') + 1] if '--out' in sys.argv else 'artifacts/blogsite-production-replay/fixtures'
SNAP = 'tests/BlogSite_Produktiv_Catalog_Snapshot_2026-12-30.json'
UA = 'BlogSite-ReplayRecorder/1.0 (test fixture capture; public sources only)'
GAP = {'services.nvd.nist.gov': 7.0, 'api.github.com': 2.0}
KEEP = ('etag', 'last-modified', 'content-type', 'cache-control', 'x-ratelimit-remaining', 'x-ratelimit-limit', 'retry-after', 'date')
os.makedirs(OUT, exist_ok=True)
last = {}
manifest = []
snap = json.load(open(SNAP, encoding='utf8'))
srcs = {s['id']: s for c in snap['catalogs'] for s in c['definition']['sources']}
catalog_of = {s['id']: c['key'] for c in snap['catalogs'] for s in c['definition']['sources']}

def get(fid, url, source=None, role='discovery'):
    host = re.match(r'https?://([^/]+)', url).group(1)
    wait = GAP.get(host, 1.0) - (time.time() - last.get(host, 0))
    if wait > 0: time.sleep(wait)
    req = urllib.request.Request(url, headers={'User-Agent': UA, 'Accept': 'application/json, */*'})
    status, body, hdr = 0, b'', {}
    try:
        with urllib.request.urlopen(req, timeout=40) as r:
            status, body, hdr = r.status, r.read(6_000_000), dict(r.headers)
    except urllib.error.HTTPError as e:
        status, body, hdr = e.code, e.read(200_000), dict(e.headers)
    except Exception as e:
        status, hdr = 0, {'error': type(e).__name__}
    last[host] = time.time()
    ext = 'json' if body[:1] in (b'{', b'[') else 'txt'
    path = f'{fid}.{ext}'
    if status == 200: open(os.path.join(OUT, path), 'wb').write(body)
    manifest.append({'id': fid, 'url': url, 'status': status, 'contentType': hdr.get('Content-Type', hdr.get('content-type', '')), 'fetchedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(timespec='seconds'),
        'catalog': catalog_of.get(source or ''), 'source': source, 'role': role, 'headers': {k: v for k, v in ((k.lower(), v) for k, v in hdr.items()) if k in KEEP},
        'bytes': len(body), 'sha256': hashlib.sha256(body).hexdigest() if status == 200 else None, 'file': path if status == 200 else None, 'origin': 'recorded', 'synthetic': False})
    print(f'{status:>3} {fid} ({len(body)} B)')
    return body if status == 200 else None

DISC = ['cisa-kev', 'epss-top', 'github-keycloak-reviewed', 'redhat-keycloak-discovery', 'nvd-keycloak-discovery', 'keycloak-releases']
bodies = {s: get(s, srcs[s]['url'], s) for s in DISC}

# Keycloak-CVEs aus echten Quellen: GitHub-Advisories mit CVE-ID (neueste zuerst), bestätigt durch Red Hat/NVD, wenn vorhanden
cves = []
try:
    for a in json.loads(bodies['github-keycloak-reviewed'] or b'[]'):
        if a.get('cve_id') and a['cve_id'] not in cves: cves.append(a['cve_id'])
except Exception as e: print('github parse', e)
print('Keycloak-CVEs (GitHub):', cves[:12])
pick = cves[:2] + cves[-1:] if len(cves) >= 3 else cves  # aktuell, zweitaktuell und ältestes (spätere Aktualisierungen)
for cve in pick:
    for sid, key in (('nvd-detail', 'nvd-detail'), ('epss-lookup', 'epss-lookup'), ('cveorg-record', 'cveorg-record'), ('redhat-cve', 'redhat-cve')):
        get(f'{sid}.{cve}', srcs[sid]['url'].replace('{key}', cve), sid, 'lookup')
# KEV-Beleg aus den aufgezeichneten Daten: bis zu zwei CVEs aus KEV zusätzlich als Lookup (NVD/EPSS) für die Security-Radar-Abdeckung
try:
    kev = [v['cveID'] for v in json.loads(bodies['cisa-kev'])['vulnerabilities']][-2:]
except Exception: kev = []
for cve in kev:
    for sid in ('nvd-detail', 'epss-lookup'):
        get(f'{sid}.{cve}', srcs[sid]['url'].replace('{key}', cve), sid, 'lookup')
json.dump({'recordedBy': 'tools/replay/record-fixtures.py', 'keycloakCves': pick, 'kevCves': kev, 'fixtures': manifest}, open(os.path.join(OUT, 'fixture-manifest.json'), 'w', encoding='utf8'), indent=1, ensure_ascii=False)
print('Manifest:', len(manifest), 'Einträge,', sum(1 for m in manifest if m['status'] == 200), 'ok')
