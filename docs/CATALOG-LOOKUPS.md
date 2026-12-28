# Lookups, Darstellungsregeln und Link-Richtlinien je Catalog

Erzeugt aus `catalogs/templates/*.catalog.json` (`node tools/catalog-templates/build.mjs`). Alle Logik steht im JSON des Catalogs; im Code liegen nur das Vokabular (Kennungstypen `cve`, `ghsa`, Zielfelder, Platzhalter) und die Host-Schlüssel-Zuordnung (ADR-CATALOG-020).

## Security Radar (`blogsite.security-radar`)

| Lookup-Quelle | Kennung | Host | je Lauf | Pause | Zwischenspeicher | Kennzahlen | Hinweis / Schlüssel |
|---|---|---|---|---|---|---|---|
| `nvd-detail` – NVD – Einzelabruf je CVE (CVSS, Beschreibung, Verweise) | cve | services.nvd.nist.gov | 60 | 7 s | 14 Tage | cvss, severity, vector, cwe, status, Verweise | Quellenhinweis; optional NVD_API_KEY (agent.env) |
| `epss-lookup` – FIRST EPSS – Einzelabruf je CVE (Wahrscheinlichkeit der Ausnutzung) | cve | api.first.org | 100 | 1 s | 1 Tage | epss, percentile | – |
| `cveorg-record` – CVE Program – Eintrag je CVE (offizielle Beschreibung, Produkte, Verweise) | cve | cveawg.mitre.org | 20 | 1 s | 14 Tage | state, Verweise | – |
| `msrc-cve` – Microsoft MSRC – Einzelabruf je CVE (ausgenutzt?, Einstufung, CVSS) | cve | api.msrc.microsoft.com | 20 | 1 s | 7 Tage | severity, cvss, exploited, disclosed, impact, status | – |
| `ubuntu-cve` – Ubuntu – Einzelabruf je CVE (Priorität, Status, CVSS) | cve | ubuntu.com | 20 | 1 s | 14 Tage | priority, cvss, status | – |
| `redhat-cve` – Red Hat – Einzelabruf je CVE (Einstufung, CVSS, Status) | cve | access.redhat.com | 20 | 1 s | 14 Tage | severity, cvss, vector | – |

Darstellung im Recherche-Kontext (`display`): `cisa-kev` → Kennzeichen „CISA KEV: aktiv ausgenutzt“; `epss-top`, Vorlage für die Zusammenfassung.

Quellenhinweise: `nvd-detail` (werden Berichten automatisch angehängt).
