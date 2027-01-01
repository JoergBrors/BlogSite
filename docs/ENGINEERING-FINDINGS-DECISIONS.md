# Historische Befunde: Ursache und Entscheidungsempfehlung

Stand AP16 (2026-12-31). Quelle der Befunde: `tools/capabilities/findings.json`. Status bleibt offen, bis die Entscheidung getroffen ist; keine Änderung an Produktivdaten ohne Freigabe.

| Befund | Ursachenbewertung | Empfehlung | Entscheidung nötig |
|---|---|---|---|
| F-01 `catalog_list` zeigt weniger als `catalog_get` erreicht | Gewollt: Vorlagen werden in der Liste ausgeblendet, `catalog_get` liest jede öffentliche Definition. Kein Sicherheitsrisiko. | Verhalten belassen, in Beschreibung dokumentieren; Alternative: Parameter `includeTemplates`. | A (belassen) oder B (Parameter) |
| F-02 NVD-Discovery erfasst nur 200 von 451 Treffern | Quellenfenster ohne Paginierung; Datenlücke ist im Quality Gate sichtbar. | Korrigiert (2027-01-01): `lastModStartDate` ist mit festen URLs nicht abbildbar. Umgesetzt: Quellenfeld `maxRecords` (bis 500); Produktiv: `resultsPerPage=500` und `maxRecords: 500` per Engineering-Entwurf, wirksam mit neuem Agent. Details: `docs/ENGINEERING-F02-F14-ENTSCHEIDUNG.md`. Paginierung erst nach eigener ADR. | Freigabe des Auftrags |
| F-12 Fremde CVE-Kennungen am Datensatz | Kennungen aus Beschreibungen sind Hinweise, kein Defekt. | Akzeptieren oder Kopf-Kennung `primaryIdentifier` einführen. | Akzeptieren oder Feature |
| F-13 Abhängigkeit von Security Radar | Bewusste Cross-Catalog-Kopplung, im Admin nicht sichtbar. | Warnung bei Aktivierung ohne Ziel; Quality-Befund `target_missing`; keine automatische Kopplung. | Umsetzung ja/nein |
| F-14 `maxBytes` 500000 ⇒ `too_large` | Limit wirkt korrekt, Wert zu klein für Research-Seiten. | `maxBytes` je Regel auf höchstens 1 000 000 (Schema-Obergrenze; 1 500 000 wäre ungültig) per Engineering-Auftrag mit Freigabe; robots.txt/Bedingungen beachten (AP14). | Freigabe des Auftrags |
| F-16 Migrationen 014/028/029/051/052 nicht idempotent | Altmigrationen setzen Vorwärtslauf über `schema_migrations` voraus; 063–065 sind idempotent. | Migrator-Kommentar korrigieren, alte Dateien nicht anfassen. | Kommentar-Korrektur ja/nein |
