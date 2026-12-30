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
srcs = {}  # Szenario Security Radar: Quellen-IDs gelten für den Catalog blogsite.security-radar (gleiche IDs in anderen Catalogs haben teils andere URLs)
for c in snap['catalogs']:
    if c['key'] == 'blogsite.security-radar':
        srcs.update({s['id']: s for s in c['definition']['sources']})
catalog_of = {i: 'blogsite.security-radar' for i in srcs}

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

# Nachaufzeichnung: exakt die Adressen, die die Pipeline im Replay angefragt hat und die noch keine Fixture haben (nur solche, die eine der genannten Kennungen enthalten)
if '--misses' in sys.argv:
    mp = json.load(open(os.path.join(OUT, 'fixture-manifest.json'), encoding='utf8'))
    manifest.extend(mp['fixtures'])
    have = {m['url'] for m in manifest}
    want = sys.argv[sys.argv.index('--contains') + 1].split(',')
    todo = [u for u in json.load(open(sys.argv[sys.argv.index('--misses') + 1]))['allMisses'] if any(w in u for w in want) and u not in have]
    if '--per-host' in sys.argv:  # nur wenige Seiten je Host (Urheberrecht/Höflichkeit): erste N je Host
        n_, cnt = int(sys.argv[sys.argv.index('--per-host') + 1]), {}
        keep = []
        for u in todo:
            h_ = re.match(r'https?://([^/]+)', u).group(1)
            cnt[h_] = cnt.get(h_, 0) + 1
            if cnt[h_] <= n_: keep.append(u)
        todo = keep
    for u in todo:
        host = re.match(r'https?://([^/]+)', u).group(1)
        sid = next((i for i, x in srcs.items() if x.get('url', '').split('{')[0].split('?')[0] and u.startswith(x['url'].split('{')[0].split('?')[0]) and x.get('lookup')), None)
        get('url.' + hashlib.sha256(u.encode()).hexdigest()[:10], u, sid, 'lookup-exact-url')
    mp['fixtures'] = manifest
    json.dump(mp, open(os.path.join(OUT, 'fixture-manifest.json'), 'w', encoding='utf8'), indent=1, ensure_ascii=False)
    print('nachaufgezeichnet:', len(todo)); sys.exit(0)

# Nachaufzeichnung der Einzel-Lookups für genannte CVEs (Security-Radar-Quellen)
if '--lookups' in sys.argv:
    mp = json.load(open(os.path.join(OUT, 'fixture-manifest.json'), encoding='utf8')); manifest.extend(mp['fixtures']); have = {m['url'] for m in manifest}
    for cve in sys.argv[sys.argv.index('--lookups') + 1].split(','):
        for sid in ('nvd-detail', 'epss-lookup', 'cveorg-record', 'redhat-cve'):
            u = srcs[sid]['url'].replace('{key}', cve)
            if u not in have: get(f'{sid}.{cve}', u, sid, 'lookup')
    mp['fixtures'] = manifest; json.dump(mp, open(os.path.join(OUT, 'fixture-manifest.json'), 'w', encoding='utf8'), indent=1, ensure_ascii=False); sys.exit(0)

# Szenario Security Community: alle aktivierten Feeds des Catalogs blogsite.security-community einmal (Artikelseiten folgen exakt nach den Replay-Anfragen: --misses)
if '--scenario' in sys.argv and sys.argv[sys.argv.index('--scenario') + 1] in ('community', 'commvault', 'apple'):
    ckey = {'community': 'blogsite.security-community', 'commvault': 'blogsite.commvault-technical-v2', 'apple': 'blogsite.apple-macos-v2'}[sys.argv[sys.argv.index('--scenario') + 1]]
    mp = json.load(open(os.path.join(OUT, 'fixture-manifest.json'), encoding='utf8')); manifest.extend(mp['fixtures']); have = {m['url'] for m in manifest}
    cc = next(c for c in snap['catalogs'] if c['key'] == ckey)
    for s_ in cc['definition']['sources']:
        if s_.get('enabled') and not s_.get('lookup') and s_['url'] not in have: get(ckey.split('.')[-1] + '.' + s_['id'], s_['url'], s_['id'])
    mp['fixtures'] = manifest; json.dump(mp, open(os.path.join(OUT, 'fixture-manifest.json'), 'w', encoding='utf8'), indent=1, ensure_ascii=False)
    print('Manifest:', len(manifest)); sys.exit(0)

# Szenario Mehrfach-CVE: dieselbe CVE aus mehreren Quellen (NVD-Backfill ×2, GitHub, Red Hat, CVE-Liste, KEV); ergänzt das bestehende Manifest
if '--scenario' in sys.argv and sys.argv[sys.argv.index('--scenario') + 1] == 'multi':
    mp = json.load(open(os.path.join(OUT, 'fixture-manifest.json'), encoding='utf8')); manifest.extend(mp['fixtures']); have = {m['url'] for m in manifest}
    for sid in ['nvd-critical-backfill-202612', 'nvd-critical-modified-backfill-202612', 'github-critical-reviewed', 'github-advisories', 'redhat-critical-discovery', 'cvelist-new', 'cisa-kev']:
        if srcs[sid]['url'] not in have: get(sid, srcs[sid]['url'], sid)
        elif sid == 'cvelist-new': pass
    mp['fixtures'] = manifest; json.dump(mp, open(os.path.join(OUT, 'fixture-manifest.json'), 'w', encoding='utf8'), indent=1, ensure_ascii=False)
    print('Manifest:', len(manifest)); sys.exit(0)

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
