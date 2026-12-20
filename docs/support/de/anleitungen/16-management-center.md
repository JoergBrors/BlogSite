# Management Center, Cockpit und Monitoring

Das **Management Center** ist die Administration von BlogSite. Links die Navigation (Betrieb, Agentenplattform, Redaktion, Sicherheit, System), unten Design (Hell, Dunkel, System) und Einklappen. Auf dem Handy öffnet das Menü über die Schaltfläche oben. Du siehst nur Bereiche, für die deine Rolle reicht.

## Cockpit
Das Cockpit unter **Betrieb → Cockpit** zeigt auf einen Blick: Runtimes online, Komponenten (aktiv, pausiert, Einrichtung erforderlich), Jobs, Fehler, offene Prüfaufgaben, Übertragungen, Konfigurationsabweichungen, Zertifikate und KI-Kosten. „Aufmerksamkeit erforderlich“ listet nur, was du tun musst, mit Link. Was nicht gemeldet wurde, steht als „nicht verfügbar“ da und wird nie als 0 angezeigt. Der frühere Systemzustand liegt unter **System → Systemzustand**.

## Monitoring und Monitormodus
**Betrieb → Monitoring** zeigt CPU, Arbeitsspeicher und Speicher je Runtime als Verlauf (Stunde, 24 Stunden, Woche, Monat) und zu jedem Diagramm eine Tabelle. Gemessen werden nur technische Zahlen; Inhalte, Prompts und Quellen werden nie übertragen. Rohwerte bleiben 7 Tage, Stundenwerte 90 Tage.

Filter gibt es nach Runtime, Komponente und Provider. Die Runtime-Detailseite hat Reiter (Übersicht, Komponenten, Benutzer, Konfiguration, Monitoring, Diagnose, Zertifikate, Historie).

Der **Vollbild-Monitormodus** (Schaltfläche „Vollbild-Monitormodus“) blendet die Navigation aus und eignet sich für einen zweiten Bildschirm. Er ist nur lesend, lädt alle 10, 30 oder 60 Sekunden nach und zeigt die Datenaktualität. Schlägt eine Aktualisierung fehl, steht dort „Daten sind nicht aktuell“. Läuft deine Sitzung ab, lädt die Seite neu und verlangt die Anmeldung. Optional wechselt „Ansicht wechseln“ alle 15 Sekunden reihum zwischen den Runtimes. „Monitormodus beenden“ führt zurück.

## Komponente anlegen (Assistent)
**Agentenplattform → Komponenten → Neue Komponente.** Die Reiter führen durch Typ und Name, Aufgabe, Zeitplan, Quellen, MCP-Tools und Sicherheit. Danach weist du die Komponente einer Runtime zu. Fehlt etwas (zum Beispiel ein Empfängerschlüssel), zeigt die Komponente **Einrichtung erforderlich**: Sie startet keine Läufe und verursacht keine Kosten, bis du es behebst.

## Komponente im Detail
Die Detailseite hat Reiter für Übersicht, Konfiguration, Zeitplan, Quellen, MCP-Tools, Sicherheit, Laufhistorie, Kosten und Versionen. **Kosten** unterscheidet *gemessen* (von der Runtime gemeldet), *ohne Angabe* und *geschätzt*. Die Schätzung ist nur der Durchschnitt der gemessenen Läufe mal Anzahl der Läufe ohne Angabe und nie Teil der gemessenen Summe. **Duplizieren** legt eine nicht zugewiesene Kopie an. **Archivieren** blendet die Komponente aus (die Runtime beendet sie nach dem laufenden Lauf, die Historie bleibt); unter „Archivierte anzeigen“ stellst du sie wieder her.

## Zeitplaneditor
Du wählst: manuell, alle X Minuten (mindestens 5), täglich, an bestimmten Wochentagen oder Cron. Eine Zusammenfassung beschreibt den Plan in Worten. Mehrere Wochentage werden als Cron gespeichert (Sonntag = 0). Die Zeitzone gilt für die Runtime.

## Empfängerschlüssel
Unter **Agentenplattform → Empfängerschlüssel** pflegst du **öffentliche** age-Schlüssel (`age1…`). Ergebnisse werden damit verschlüsselt, bevor sie BlogSite erreichen. Gib nie einen privaten Schlüssel ein (er wird abgewiesen). Beim **Ersetzen** erhalten alle betroffenen Komponenten eine neue Version.

**Lokale Freigabe:** Neue oder geänderte Empfängerschlüssel wendet die Runtime erst an, nachdem du sie in der lokalen Oberfläche unter „Verbindungen → Zentrale Konfiguration“ freigegeben hast. Bis dahin läuft die letzte gültige Konfiguration weiter.

## Lokales Agent Cockpit
Die Startseite der lokalen Agent-Oberfläche zeigt dieselben Statusfarben: Verbindung, Komponenten, laufende Jobs, Fehler der letzten 24 Stunden, Übertragungen, zentrale Konfiguration, Ressourcen und eine Komponentenliste. Sie lädt nichts aus dem Internet.

## Fehlerbehebung
- **„Einrichtung erforderlich“:** Empfängerschlüssel wählen oder lokal das Provider-Geheimnis hinterlegen.
- **„Wartet auf Freigabe“:** Lokale Oberfläche öffnen, Freigabe prüfen und bestätigen.
- **Monitoring leer:** Die Runtime muss eine aktuelle Agent-Version haben und synchronisieren; ältere Versionen melden keine Messwerte.
