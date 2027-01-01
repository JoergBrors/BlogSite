# Entscheidungsvorlage F-02 und F-14 (Stand 2027-01-01)

Änderungen an Produktiv-Catalogs sind hier **nicht** ausgeführt. Grundlage: Code im Repo und der lokale Snapshot vom 2026-12-30 (Momentaufnahme; Produktion kann abweichen).

## F-02 – NVD-Discovery Keycloak erfasst nur 200 von 451 Treffern
**Ursache.** Quelle `nvd-keycloak-discovery` im Catalog `blogsite.security-radar`: URL `…/cves/2.0?keywordSearch=Keycloak&resultsPerPage=200` – NVD liefert dann nur die ersten 200 (älteste zuerst). Zusätzlich schnitt der Agent jede Quelle hart bei 200 Datensätzen ab (`MAX_RECORDS`). Die frühere Empfehlung (`lastModStartDate`-Fenster) ist mit festen Quell-URLs nicht abbildbar (`docs/CATALOG-SOURCES.md`; NVD erlaubt höchstens 120 Tage).

**Umgesetzt im Code (Agent 0.2.8 oder später wirksam, Server: Schema akzeptiert das Feld):** optionales Quellenfeld `maxRecords` (ganze Zahl 1–500). Ohne Angabe bleibt 200. Alte Agents ignorieren das Feld und bleiben bei 200. Der Upload läuft bereits in 50er-Blöcken, die Server-Grenze von 200 gilt je Aufruf.

**Produktiv-Änderung (Betreiber-Freigabe, Engineering-Entwurf im Cockpit):** an der Quelle `resultsPerPage=500` (NVD erlaubt bis 2000) und `maxRecords: 500`. Vorher prüfen: Antwortgröße bei 451 Treffern (Agent-Limit 5 MB, nicht gemessen), NVD-Rate-Limit, Wirkung auf Speicher und Laufzeit. Bis der Agent aktualisiert ist, bleibt es bei 200 (zu Lasten der nicht erfassten Treffer).

## F-14 – `article_url` mit `maxBytes` 500000 ergibt `too_large`
**Ursache.** Das Limit wirkt korrekt (kein Defekt). Die frühere Empfehlung von 1 500 000 ist **nicht zulässig**: `CatalogSchemaV2` erlaubt `maxBytes` nur von 10 000 bis 1 000 000.

**Empfehlung.** Je betroffener Regel `maxBytes` auf höchstens 1 000 000 setzen (Engineering-Entwurf, Freigabe im Cockpit). Eine Anhebung über 1 MB bräuchte eine Schemaänderung mit ADR-Vermerk; nur nötig, wenn Seiten über 1 MB wirklich gebraucht werden. Robots.txt und Nutzungsbedingungen bleiben zu beachten (robots.txt wird nicht ausgewertet). Welche Regeln in Produktion betroffen sind, ist aus dem Repo nicht ersichtlich (Anreicherungsstatistik im Cockpit).

## Status
F-02: Mechanismus umgesetzt, Produktivänderung und Agent-Release ausstehend. F-14: Produktivänderung ausstehend. Beide bleiben im Register `open`.
