# ADR-CATALOG-019 – Lokale Regel-Vorschau im Browser (Sandbox)

Status: angenommen · Ergänzt ADR-CATALOG-016 (Vorschau mit Testkennung)

## Kontext
Die Vorschau im Rule Builder läuft über den Agent (Abruf + Zuordnung) und braucht Synchronisation. Beim Fehlersuchen (z. B. CVSS nur in `cvssMetricV40`, leere Zielfelder, falscher Listenpfad) ist eine sofortige Rückmeldung ohne Agent hilfreich.

## Entscheidung
- Im Reiter **Regeln** gibt es für JSON-Quellen den Bereich „Lokale Vorschau im Browser“: Beispielantwort einfügen (≤300 KB), Regeln aus dem Formular (Listenpfad, Feldzuordnung, Kennzahlen, Verweise, Link-Erkennung, Filter) werden sofort angewendet (`public/assets/js/rules-sandbox.js`).
- **Sandbox heißt hier:** nur `JSON.parse`, Feldpfade (ohne `__proto__`/`constructor`) und feste Filter; kein `eval`, keine Netzzugriffe, nichts wird gesendet oder gespeichert; Ausgabe nur über `textContent`. Passt zur CSP (`script-src 'self'`, `connect-src 'self'`).
- Diagnose: Anzahl Einträge/übernommen/gefiltert/Duplikate/ohne Titel, Hinweis auf Zielfelder, die in allen Einträgen leer bleiben, oberste Felder bei falschem Listenpfad, JSON-Fehlertext.
- Die Logik spiegelt `agent/src/catalog/adapters.mjs`; ein **Paritätstest** (`agent/test/sandbox-parity.test.mjs`) vergleicht Datensätze und Filter beider Implementierungen, damit sie nicht auseinanderlaufen.

## Grenzen
Nur JSON (RSS/Atom/CSV nutzen die automatische Zuordnung bzw. die Agent-Vorschau). Abrufen kann der Browser nicht (CSP/CORS): die Beispielantwort muss eingefügt werden. Ersetzt weder Health-Check noch Agent-Vorschau (Erreichbarkeit, Redirects, Link-Richtlinie, Drift bleiben dort).
