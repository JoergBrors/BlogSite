"""Prüft composer.lock gegen die Packagist-Sicherheitsmeldungen (SEC-T18). Es werden nur öffentliche Paketnamen gesendet."""
import json, sys, urllib.request, urllib.parse
lock = json.load(open('composer.lock', encoding='utf-8'))
pk = [p['name'] for p in lock['packages'] + lock.get('packages-dev', [])]
body = urllib.parse.urlencode([('packages[]', n) for n in pk]).encode()
req = urllib.request.Request('https://packagist.org/api/security-advisories/', data=body, headers={'User-Agent': 'blogsite-audit'})
adv = json.load(urllib.request.urlopen(req, timeout=30)).get('advisories', {})
ver = {p['name']: p['version'].lstrip('v') for p in lock['packages'] + lock.get('packages-dev', [])}
import re
def vt(v): return tuple(int(x) for x in (re.findall(r'\d+', v) + ['0', '0', '0'])[:3])
def cmp_ok(op, a, b):
    return {'<': a < b, '<=': a <= b, '>': a > b, '>=': a >= b, '=': a == b, '==': a == b}[op]
def matches(version, expr):
    v = vt(version)
    for alt in expr.split('|'):
        alt = alt.strip()
        m = re.fullmatch(r'(\d[\w.]*)\s*-\s*(\d[\w.]*)', alt)
        if m:
            if vt(m.group(1)) <= v <= vt(m.group(2)): return True
            continue
        parts = [x.strip() for x in alt.split(',') if x.strip()]
        if parts and all((lambda mm: cmp_ok(mm.group(1) or '=', v, vt(mm.group(2))))(re.fullmatch(r'(<=|>=|<|>|==|=)?\s*(\d[\w.]*)', x)) for x in parts): return True
    return False
bad = 0
for n, items in adv.items():
    for a in items:
        cs = a.get('affectedVersions', '')
        if matches(ver[n], cs):
            print(f"BETROFFEN {n} {ver[n]}: {a.get('title')} ({cs})"); bad += 1
print(f'{len(pk)} Pakete geprüft, {bad} betroffene Meldungen für die installierten Versionen')
sys.exit(1 if bad else 0)
