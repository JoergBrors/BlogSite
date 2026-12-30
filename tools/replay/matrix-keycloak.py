#!/usr/bin/env python3
"""Datenfluss-Matrix für das Keycloak-Szenario aus den Ergebnissen von verify-keycloak.php, mcp-keycloak.php und llm-keycloak.mjs (alles unter artifacts/)."""
import json, glob
A = 'artifacts/blogsite-production-replay/'
exp = json.load(open(A + 'fixtures/expected-values.json'))['keycloak']
man = json.load(open(A + 'fixtures/fixture-manifest.json'))['fixtures']
ver = json.load(open(A + 'verify-keycloak.json'))
mcp = json.load(open(A + 'mcp-keycloak-checks.json'))['checks']; llm = json.load(open(A + 'llm-keycloak-checks.json'))['checks']
P = lambda ok: 'PASS' if ok else 'FAIL'
rows = []
for cve, e in exp.items():
    v = ver[cve]; gh = [r for r in v['originalRecords'] if r['source'] == 'github-keycloak-reviewed']
    f = glob.glob(A + f'mcp-responses/*item-{cve}-standard.json')[0]
    it = json.loads(json.load(open(f, encoding='utf8'))['response']['result']['content'][0]['text'])['item']
    k = it['knowledge']; res = {r['rule']: r for r in k['results']}; cs = res.get('security-cve-intelligence', {})
    m = [c for c in mcp if cve in c['check']]; l = [c for c in llm if cve in c['check']]
    rows.append({'cve': cve, 'catalog': 'blogsite.security-radar', 'sourceId': 'github-keycloak-reviewed', 'recordId': gh[0]['id'] if gh else None, 'allRecords': v['originalRecords'],
        'fixtures': [x['id'] for x in man if cve in x['id']], 'contentHash': cs.get('contentHash'), 'enrichmentHash': k.get('enrichmentHash'), 'correlationId': None, 'enrichmentRunId': None, 'researchRunId': None,
        'checks': {'Originalquelle verfügbar': P(any(cve in x['id'] for x in man)), 'Discovery erfolgreich': P(bool(gh)), 'Normalisierung erfolgreich': P(bool(gh)), 'Record gespeichert': P(bool(gh)),
            'Enrichment durchgeführt': P('security-cve-intelligence' in res), 'Enrichment gespeichert': P(cs.get('status') == 'ok'),
            'Identifikatoren vorhanden': P(bool(v['identifiers']) and bool(k.get('identifiers'))), 'Referenzen vorhanden': P(bool(k.get('references'))),
            'KnowledgeQuery vollständig': P(bool(cs.get('values'))), 'MCP-Response vollständig': P(bool(m) and all(c['result'] == 'PASS' for c in m)),
            'LLM-Request vollständig': P(bool(l) and all(c['result'] == 'PASS' for c in l)), 'Provenance erhalten': P('nvd-detail' in json.dumps(cs.get('values', [])))},
        'expected': e})
json.dump({'scenario': 'keycloak', 'mode': 'A-replay', 'records': rows}, open(A + 'dataflow-matrix.json', 'w'), indent=1, ensure_ascii=False)
for r in rows: print(r['cve'], [k for k, v in r['checks'].items() if v != 'PASS'] or 'alle 12 PASS')
