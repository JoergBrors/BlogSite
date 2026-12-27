# Catalogs: Informationsquellen verwalten

Ein **Catalog** bündelt Informationsquellen (RSS, Atom, JSON, CSV) und legt fest, wie daraus Einträge werden. Komponenten können Catalogs nutzen, statt Quellen einzeln zu pflegen. Die Verwaltung finden Sie unter **Verwaltung → Catalogs**.

## Erste Schritte
1. **Vorlage übernehmen** (12 Standard-Vorlagen mit geprüften Quellen) oder einen Catalog **importieren** (JSON, Bundle, OPML, CSV).
2. Catalog und Quellen sind nach dem Anlegen **deaktiviert**. Prüfen Sie sie im Tab **Prüfung** (Health-Check durch Ihren Agent) und aktivieren Sie sie bewusst.
3. Im Tab **Regeln** legen Sie fest, welche Felder Titel, Adresse und Datum liefern und was ausgeblendet wird. „Felder erkennen“ zeigt die Felder der Quelle, „Vorschau anfordern“ das Ergebnis der Regeln.
4. Binden Sie den Catalog in einer Komponente ein (**kombinieren** mit den eigenen Quellen oder **ersetzen**).

## Wo wird verarbeitet?
Der **Agent** ruft die Quellen ab, nicht der Webserver. Auf dem Webserver liegen nur die Definitionen (versioniert, mit Rollback) und – bei **öffentlichen** Catalogs – die Ergebnisse samt Historie. **Private** Catalogs speichern nie Klartext auf dem Webserver.

## Ergebnisse, Historie, Aufbewahrung
Tab **Ergebnisse**: Einträge mit Filter und Revisionsverlauf (eine neue Revision entsteht, wenn sich der Inhalt ändert). Die Aufbewahrung (1–730 Tage, Standard 90) stellen Sie je Catalog ein; vor dem Verkürzen sehen Sie, wie viele Einträge entfielen.

## Sicherheit
- Catalogs enthalten keine Zugangsdaten und keinen Code; Regeln sind reine Feldpfade und feste Filter.
- Der Import aktiviert nie etwas. Quellen müssen https verwenden; interne Adressen sind gesperrt.
- Inhalte aus Quellen gelten als unvertrauenswürdig und werden nie automatisch veröffentlicht.
- Neue Agent-Funktionen (Catalog-Abruf, Health-Check, Regel-Vorschau) brauchen ein aktuelles Agent-Paket.

## Export
Pro Catalog als JSON, OPML oder CSV; alle Catalogs als Bundle.
