# Backup und Restore

Portables Datenbank-Backup ohne `mysqldump` und ohne Datenbank-Adminrecht (STRATO). Format: JSON-Lines (`blogsite-backup-1`), binärsicher, mit SHA-256 über alle Zeilen und Zeilenzahlen je Tabelle.

## Was gesichert wird – und was nicht
- **Im DB-Backup:** öffentliche Artikel, Versionen, Medien, verschlüsselte Entwürfe (nur age-Chiffrat), Agenten, Jobzustände und Ergebnis-Chiffrate, Audit, Migrationsstand. Nicht enthalten: `rate_limits` (flüchtig).
- **Nie im Backup:** private Klartexte, age-Schlüssel, Sitzungen, `config/.env`, Zertifikate. Diese Dinge gehören nicht in dieselbe Sicherung.
- **Separat zu sichern:** `config/.env` und das Entra-Zertifikat (verschlüsselt ablegen) sowie – am wichtigsten – die **Schlüsseldatei der Autoren-App** (`blogsite-schluessel.age`) mit der Passphrase an einem anderen Ort. Ohne sie sind die gesicherten Entwürfe unwiederbringlich verschlüsselt.

## Backup
```
php tools/backup.php /sicherer/pfad/blogsite-2026-12-18.jsonl
```
Die Zieldatei darf nicht existieren. Die Ausgabe nennt Tabellen, Zeilen und Prüfsumme (zusätzlich getrennt notieren).

## Restore (Ziel: leere Datenbank, Migrationen nicht vorher ausführen)
```
php tools/restore.php /sicherer/pfad/blogsite-2026-12-18.jsonl
```
Regeln: Die Prüfsumme wird vor dem ersten Schreibzugriff geprüft; vorhandene Tabellen werden nie überschrieben (Abbruch); Zeilenzahlen werden nach dem Import verglichen. **Alle Agenten sind danach deaktiviert:** erst externe Läufe beim Provider abgleichen (laufende/abgeschlossene Runs), dann unter `/admin/agenten` wieder aktivieren, sonst drohen doppelte Läufe.

Danach: `config/.env` und Zertifikat wiederherstellen, `/auth` mit Entra testen, Entwurf mit der Offline-Schlüsseldatei lokal öffnen.

## Übung (automatisiert)
`npm run restore` in `tests/e2e` führt die Übung mit synthetischen Daten aus: Schlüssel anlegen → Entwurf verschlüsselt hochladen → Backup → Backup-Datei auf Klartextmarker/Schlüssel/Geheimnisse prüfen → defektes und abgeschnittenes Backup ablehnen → Restore in leere Tabellen mit Präfix `rt_` → Zeilen-Prüfsummen je Tabelle vergleichen → Entschlüsselung nur mit der Offline-Schlüsseldatei (falsche Passphrase, fremder Schlüssel und manipuliertes Chiffrat scheitern). Die Übung füllt vorher auch die später hinzugekommenen Tabellen (Agenten-Ergebnis mit zugewiesener Prüfaufgabe, Benutzerübersicht, Benachrichtigungsprotokoll, MCP-Server) und prüft, dass sie gesichert und identisch wiederhergestellt werden, die Zuweisung erhalten bleibt und das Backup keine Namen oder E-Mail-Adressen enthält. Neue Tabellen werden automatisch erfasst (Backup und Vergleich lesen `SHOW TABLES`); die Übung sollte bei jeder neuen Tabelle um Testdaten ergänzt werden (`tests/e2e/restore-seed.php`).

Die Catalog-Tabellen (`catalogs`, `catalog_versions`, `catalog_checks`, `catalog_records`, `catalog_record_revisions`, `catalog_runs`) werden wie alle Tabellen über `SHOW TABLES` automatisch gesichert; Ergebnisse stammen nur aus öffentlichen Catalogs. Ältere Ergebnisse fallen nach der Aufbewahrungsfrist je Catalog weg und sollten im Restore-Plan nicht als Archiv gelten.

**Grenze:** Lokal darf der Dev-Datenbankbenutzer keine zweite Datenbank anlegen; die Übung läuft deshalb in Präfix-Tabellen derselben Datenbank. Ein echter Restore auf einem anderen Host (SEC-T22) ist vor dem Produktivbetrieb manuell zu üben und im Abnahmebericht zu vermerken.

Wissensspeicher und KI-Nutzung (Migrationen 038–042: `source_definitions`, `catalog_sources`, `evidence_records`, `technical_*`, `ai_usage`) liegen in derselben Datenbank und werden ebenfalls ueber `SHOW TABLES` gesichert. Hinweis: Der Wissensspeicher enthaelt nur Daten oeffentlicher Catalogs; nach einem Restore bleiben Fakten und Belege erhalten, der Agent ruft Quellen beim naechsten Zyklus erneut ab (bedingte Abrufe). Nicht Teil der Sicherung: agentlokaler Zustand (SQLite des Agents, u. a. Analyse-Cache und `batches`). `tests/e2e/restore-seed.php` wurde fuer die neuen Tabellen nicht erweitert.
