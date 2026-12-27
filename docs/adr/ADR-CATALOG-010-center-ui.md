# ADR-CATALOG-010 – Catalog Center (UI)
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Navigation „Catalogs“ im Admin-Bereich; Liste mit Status, Vorlagenbibliothek, Import/Export. Detailseite mit Tabs: Übersicht, Quellen, Regeln, Ergebnisse, Prüfung, Versionen, Definition.
- Designsystem: nur Tokens, keine Inline-Styles/-Skripte (CSP `script-src 'self'`), Tabellen `checks`, Hinweise per `notice`; Formulare ohne JavaScript (Einfach- und Expertenmodus sind dasselbe Formular mit Pfad-Vorschlagsliste), vollständig per Tastatur bedienbar, Server-Rendering für Mobile und Desktop.
- Änderungen erzeugen immer eine neue Version; Aktionen sind CSRF-geschützt, rate-limitiert und auditiert. Verkürzen der Aufbewahrung erfordert Bestätigung, wenn Daten entfielen.
- Nicht im Browser geprüft; belegt durch Render-Tests gegen einen Testserver mit synthetischer Sitzung.
