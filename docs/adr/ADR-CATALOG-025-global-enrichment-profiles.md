# ADR-CATALOG-025 – Globale Anreicherungsprofile mit Verweis

Status: angenommen (Entscheidung des Betreibers), ergänzt ADR-CATALOG-024.

## Entscheidung
- **Global** (zentrale Seite „Anreicherung“): versionierte Profile (`enrichment_profiles`, Migration 056) plus eingebaute, nur lesbare Vorlagen aus `catalogs/enrichment-templates`. Profile enthalten Regeldaten, nie Zugangsdaten oder Code.
- **Spezifisch** (je Catalog): Hosts, Limits, Quellenzuordnung. Eine Catalog-Regel trägt ihre **aufgelöste, anpassbare Regel** und zusätzlich `profile: {id, version}`. Dadurch braucht der Agent keine Auflösung und der Catalog bleibt eigenständig lauffähig; Änderungen am Profil wirken erst, wenn sie dort bewusst übernommen werden.
- **Export:** V2-Catalogs liefern die verwiesenen Profile unter `profiles` mit.
- **Import:** fehlende Profile werden angelegt, identische wiederverwendet, abweichende als **Kopie unter neuer ID** importiert; die Regeln des Catalogs verweisen danach auf die Kopie. Fehlt ein Profil in der Datei, bleibt die Regel ohne Verweis erhalten. Der Import aktiviert weiterhin nichts.
- Profile werden mit derselben Validierung geprüft wie Catalog-Regeln (Hosts, Limits, verbotene Felder); Löschen ist gesperrt, solange Catalogs darauf verweisen.

## Grenzen
Kein automatisches „Auf neue Profilversion aktualisieren“ im Catalog (offen); eingebaute Profile sind nur über Kopie änderbar; Auflösung geschieht nicht zur Laufzeit.
