# F-02: Schritte für die Produktivänderung (Stand 2027-01-01, nichts ausgeführt)

Grundlage: [ENGINEERING-F02-F14-ENTSCHEIDUNG](ENGINEERING-F02-F14-ENTSCHEIDUNG.md). Die Quelle `nvd-keycloak-discovery` im Catalog `blogsite.security-radar` liefert höchstens 200 von 451 Treffern (`resultsPerPage=200`, Agent-Grenze 200). Der Produktivstand der Catalog-Definition ist **nicht bestätigt** (nur lokaler Snapshot vom 2026-12-30). Jeder Schritt braucht die Freigabe des Betreibers; Agents und MCP aktivieren nichts.

| # | Schritt | Wer | Nachweis |
|---|---|---|---|
| 1 | Voraussetzung: Agent ab 0.2.7 (Feld `maxRecords`; aktuell veröffentlicht ist 0.2.11, Stand 2027-01-02) läuft auf der Runtime, die diese Quelle abruft. Pakete und Image sind veröffentlicht, die Installation beim Betreiber ist **nicht** geprüft. Ein älterer Agent ignoriert `maxRecords` und bleibt bei 200. | Betreiber | Cockpit: Agent-Version ab 0.2.7, Fähigkeit `engineering.run` |
| 2 | Antwortgröße und Rate-Limit abschätzen: ein einzelner lesender Abruf der NVD-Anfrage mit `resultsPerPage=500`; Agent-Limit für den Antworttext 5 MB (bei 451 CVE-Einträgen nicht gemessen). Kein produktiver Massenabruf. Vorher Freigabe, danach Größe und Trefferzahl notieren. | Betreiber oder Engineering (Quellenprüfung `source_probe`) | gemessene Bytes und `totalResults` |
| 3 | Entwurf im Cockpit anlegen (Engineering oder per Hand): an der Quelle `resultsPerPage=500` und `maxRecords: 500`. Andere Quellen und Regeln bleiben unverändert. | Engineering (Entwurf) | Entwurf mit Diff |
| 4 | Quality Report und isolierter Dry-Run prüfen: Schema gültig (`maxRecords` 1–500), keine Warnungen zu Abhängigkeiten, Dry-Run zeigt 451 statt 200 Datensätze. | Betreiber | Bericht im Cockpit |
| 5 | Freigabe ausschließlich im Cockpit (`/admin/freigaben`); danach Aktivierung durch den Betreiber. | Betreiber | neue Catalog-Revision |
| 6 | Nachprüfung nach dem nächsten Abruf: 451 Datensätze, Anreicherung läuft, keine Rate-Limit-Fehler (HTTP 403/429). Dann F-02 im Register schließen. | Betreiber | Catalog-Detail, Anreicherungsübersicht |

**Rückweg:** vorherige Catalog-Revision wieder aktivieren (Revisionsverlauf im Cockpit). Bereits gespeicherte Datensätze bleiben erhalten.
**Nicht belegt:** Verhalten gegen die echte NVD-API, Antwortgröße, Rate-Limit und die Installation des Agents (ab 0.2.7) beim Betreiber.
