# Deploy-Checkliste Produktion: Stand `main` 632270e

Nichts davon ist ausgeführt. Ausgeliefert wird nur über den Workflow `deploy-strato` (manuell, Text `DEPLOY`, Freigabe in der Umgebung `strato-production`, ADR-INFRA-005); jeder Schritt wird einzeln freigegeben. `config/` wird nie überschrieben. Der Produktionsstand (angewendete Migrationen, Agent-Versionen je Runtime) ist von hier aus nicht sichtbar und wurde nicht angenommen.

## 0. Was ein Deploy bringt
- Migrationen: 69 im Repo; mindestens 064–069 sind gegenüber früheren Ständen neu (Engineering, Engineering-Aufträge, MCP Scope Management, MCP-Einstellungen als Text, Runtime-Befehle, `eng_runs.input` als MEDIUMTEXT).
- Neue Funktionen: OAuth-Scope-Aushandlung, MCP-Cockpit, Einrichtungsassistent, Sammelwiderruf je Client, Toast-Meldungen in allen Admin-Seiten, Engineering-Telemetrie und Quality Gate, verlustfreier Artikelabruf (Public MCP, Public REST, geschützter MCP) mit Revisionsschutz (ADR-PUBLIC-013).
- Agent: letzter Tag `agent-v0.2.6`; die Agent-Änderungen (0.2.7) wirken erst mit einem Agent-Release. Der Server bleibt mit dem alten Agent kompatibel.

## 1. Vorab
1. Commit festlegen, CI auf `main` grün.
2. Produktionsstand erheben: angewendete Migrationen, Agent-Version je Runtime (Cockpit).
3. Datenbank sichern (`tools/backup.php`, `docs/BACKUP-RESTORE.md`), Restore-Weg gegenlesen.
4. `config/.env`: `APP_SECRET` gesetzt (≥ 32 Zeichen; signiert auch die Artikel-Cursor; nicht ändern, sonst werden Abo-Daten und Abmeldelinks ungültig).
5. Schalter bewusst wählen: `PUBLIC_MCP=1` und `PUBLIC_MCP_TOOLS` bestimmen, ob/welche öffentlichen Lesewerkzeuge live sind; die neuen REST-Endpunkte sind ohne Schalter aktiv.
6. Rechtlich: Die gespeicherte Markdown-Fassung jedes veröffentlichten Artikels wird maschinell abrufbar (Urheber-/Lizenzhinweise).

## 2. Ablauf
1. Trockenlauf (ändert nichts am Server): `deploy-strato`, `confirm=DEPLOY`, `dry_run=true` (optional `agent_packages=true`); Dateiliste prüfen (keine `.env`, Schlüssel, `router.php`).
2. Echter Lauf: `dry_run=false`; Freigabe in `strato-production`. Prüfsumme wird geprüft, Deploy-Sperre (503) während der Übertragung, ohne `config/`, ohne Löschen.
3. Migrationen laufen **automatisch beim ersten Seitenaufruf** nach dem Deploy (`App::autoMigrate` → `Migrator::runIfPending`, nur bei installierter App; Serialisierung per `GET_LOCK('blogsite_migrate', 20)`, Dateien sortiert, je Datei Eintrag in `schema_migrations`). Fehler werden nur geloggt (`BlogSite migrate: <Fehlerklasse>`), die Seite zeigt nichts; eine abgebrochene Datei wird beim nächsten Aufruf erneut versucht. Die Sicherung aus Abschnitt 1 ist daher Pflicht. Nach dem ersten Aufruf prüfen: alle 69 Einträge in `schema_migrations`, Log ohne `BlogSite migrate:`. `tools/migrate.php` ist ein Dev-Werkzeug und nicht Teil des Ablaufs.

## 3. Nach dem Deploy
- `bash tools/check-webroot.sh` (nur lesend).
- Admin: MCP-Plattform (Tabs, Einrichtungsassistent, Zustimmungsseite), Toast-Meldungen (Desktop und Mobil), Hinweis auf Catalog-Abhängigkeiten beim Aktivieren (F-13).
- Artikelabruf: `version` (Hash, ETag), `content` (paginiert, Gesamt-Hash), bedingter Abruf 304, Entwurf 404, Public MCP zeigt nur die sechs Lesewerkzeuge.
- Revisionsschutz: falscher `expectedContentHash` wird mit `version_conflict` abgelehnt.
- Engineering: nichts wird aktiviert; Aktivierung nur im Cockpit.

## 4. Rückweg
- Code: vorherigen Stand über denselben Workflow erneut deployen; Migrationen sind additiv, alte Spalten bleiben ungenutzt.
- Daten: Sicherung aus Schritt 1. Ältere Migrationen (014, 028, 029, 051, 052) sind nicht idempotent; bricht eine Migration mitten in einer DDL-Anweisung ab, heilt Wiederholen nicht – dann Restore.

## 5. Agent 0.2.7 (getrennt, erst nach dem Server)
Reihenfolge: Server zuerst, Agent danach. Version prüfen, Tag `agent-v0.2.7`, `release-docker` (Freigabe `RELEASE`) und Pakete `.msi`/`.deb` über `deploy-strato` mit `agent_packages=true` (Trockenläufe liefen auf einem früheren Stand erfolgreich, für den Zielstand neu ausführen). Vorher je Runtime die angewendete Version prüfen; die Dev-Runtime „Testdocker“ nicht mit Testbefehlen belasten.

## 6. Nicht abgedeckt
Livetests mit ChatGPT, Claude und Entra; Dev-Cloud-Abnahme des Artikelabrufs (BLOCKED); Last und HTTP-Kompression auf STRATO; Änderungen an Produktiv-Catalogs (F-02, F-14).
