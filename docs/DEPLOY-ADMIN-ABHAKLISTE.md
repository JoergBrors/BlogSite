# Admin-Abhak-Liste nach dem Deploy (Stand 589db73)

Nicht ausgeführt. Pfade stammen aus dem Code, Erwartungen aus Templates und Tests. Als Administrator anmelden; bei Schreibaktionen nur synthetische Daten verwenden und danach zurücknehmen. Gehört zu Phase C in `docs/DEPLOY-PROTOKOLL-2027-01-01.md`.

## 1. Migrationen und Stand (außerhalb des Admin)
- [ ] `cat VERSION.txt` auf dem Webspace nennt den Commit `589db73…`.
- [ ] Anzahl Einträge in `schema_migrations` ist **69** (Befehl siehe `docs/DEPLOY-PHASE-A-ABHAKLISTE.md`).
- [ ] Server-Log enthält kein `BlogSite migrate:` (Migrationsfehler werden nur geloggt, die Seite zeigt nichts).

## 2. MCP-Plattform: `/admin/mcp-plattform`
- [ ] Seite lädt; sechs Reiter: Übersicht, Clients und Verbindungen, Berechtigungen und Werkzeuggruppen, Verbindungsdiagnose, Sicherheit und Richtlinien, Tokens und Zugangshistorie.
- [ ] Übersicht: Kennzahlen „Verbundene Clients“, „Neuautorisierungen nötig“, „Engineering freigegeben“ und Laufzeit-Status erscheinen und sind anklickbar.
- [ ] Berechtigungen und Werkzeuggruppen: `article_get_content`, `_outline`, `_section`, `_sources`, `_media`, `_version` stehen in der Gruppe „Artikel lesen“ und sind standardmäßig an.
- [ ] Clients und Verbindungen: bei einem Client ist „Zugänge verwalten“ sichtbar; der Reiter Tokens zeigt „Sammelaktionen für …“ (Widerruf, Bereinigung abgelaufener Zugänge). Nur ansehen, nicht auslösen.
- [ ] `/admin/mcp-plattform/client-einrichten` lädt und führt durch die Schritte; `/admin/mcp-plattform/einrichtung?profile=catalog_engineer` zeigt Zusammenfassung und „Gesamt: …“.
- [ ] Mobil (schmales Fenster): kein seitliches Überlaufen.

## 3. Toast-Meldungen
- [ ] Harmlose Aktion mit Meldung auslösen (zum Beispiel unter `/admin/einstellungen` einen Wert unverändert speichern): Erfolg erscheint als Toast und blendet sich aus.
- [ ] Fehlermeldung (ungültige Eingabe) bleibt stehen, bis sie geschlossen wird; per Tastatur erreichbar, Escape schließt.

## 4. Catalogs
- [ ] `/admin/catalogs/<Schlüssel>`, Tab „Anreicherung“: Hinweise auf Abhängigkeiten zu anderen Catalogs erscheinen, falls vorhanden.
- [ ] Beim Aktivieren eines V2-Catalogs mit Abhängigkeit zeigt die Meldung „Hinweis zu Abhängigkeiten: …“ (nur prüfen, wenn ohnehin ein Catalog aktiviert werden soll).
- [ ] `/admin/anreicherung` lädt (Übersicht, Monitoring).

## 5. Engineering-Cockpit: `/admin/freigaben`
- [ ] Seite lädt; ein geprüfter Entwurf zeigt Quality Report und Readiness (submittable, reviewComplete, activationReadiness) getrennt. Nichts aktivieren, außer es ist ohnehin geplant.

## 6. Revisionsschutz (geschützter MCP)
- [ ] `article_request_revision` mit falschem `expectedContentHash` (und `expectedVersion`, `idempotencyKey`) aufrufen; erwartet: Ablehnung `version_conflict`, kein Auftrag angelegt. Braucht ein Token mit Schreibscope und ein freigegebenes Werkzeug. Wird das nicht getestet, bleibt es „nicht geprüft“.

## 7. Ergebnis
Alles bestanden: Migrationen sauber, Oberfläche wie getestet, Revisionsschutz greift. Jede Abweichung mit Seite, Klickweg und Fehlermeldung festhalten.
