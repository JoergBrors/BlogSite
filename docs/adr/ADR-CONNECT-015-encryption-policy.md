# ADR-CONNECT-015: Globale Verschlüsselungsrichtlinie

Status: angenommen (ausdrücklich vom Betreiber beauftragt: „global ausschaltbar, nicht nur für MCP; Methoden einzeln parametrisierbar“). Erweitert ADR-CONNECT-013 und -014; weicht bewusst vom Grundsatz „keine privaten Inhalte im Klartext auf dem Host“ ab, **nur wenn ein Administrator es einschaltet**.

## Entscheidung
- **Standard bleibt: Verschlüsselung an.** Ein globaler Schalter (Admin → Verschlüsselung) schaltet auf „aus“. Ausschalten verlangt eine ausdrückliche Bestätigung und wird auditiert (`encryption.policy`).
- Je Methode eine Abweichung: *Standard* (folgt dem Schalter) · *verschlüsselt* · *Klartext* · *gesperrt*. Methoden: `draft_upload` (Entwürfe hochladen), `review` (Prüfen/Import), `publish` (Veröffentlichen), `result_import` (Agent-Ergebnis übernehmen), `mcp_results` (öffentliche MCP-Aufträge; Standard = Gruppeneinstellung aus ADR-CONNECT-013).
- Speicher: Tabelle `app_settings` (Migration 031); Klasse `Editorial\EncryptionPolicy`. Fehlt die Tabelle, gilt „verschlüsselt“.
- **Klartext-Entwürfe** (`drafts.is_plain`, `body_plain`): Upload von `.md`/`.json` neben `.age`; der Server berechnet die Prüfsumme (`Publishing::packageHash`) selbst. Vier-Augen-Prinzip, Statusmaschine und Rollen bleiben unverändert: Reviewer lesen den Text im Browser (`/workspace/pruefungen/ID/ansicht`) und geben genau diese Prüfsumme frei; Publisher veröffentlicht den gespeicherten Text (`publishStored`), die Freigabe muss zur Prüfsumme passen.
- Gemischter Betrieb: verschlüsselte und Klartext-Entwürfe nebeneinander; ein erneuter verschlüsselter Upload setzt einen Klartext-Entwurf zurück (Klartext wird gelöscht).

## Grenzen (ehrlich)
- **Agenten/Zeitpläne** verschlüsseln ihre Ergebnisse weiter mit den Empfängerschlüsseln; Klartext gilt dort nur für öffentliche MCP-Aufträge. Klartext für geplante Läufe bräuchte eine Agent-Änderung (Zustellart je Komponente) und ist **nicht** umgesetzt.
- Ist die Verschlüsselung aus, liegen Inhalte im Klartext in der Datenbank und in Datenbank-Backups. Das ist Absicht des Betreibers; Secrets, Schlüssel und Tokens bleiben davon unberührt.
- Der Schalter wirkt nur auf neue Vorgänge; bereits gespeicherte Chiffrate werden nicht entschlüsselt.

## Tests
`EncryptionPolicyTest` (Standards, globaler Schalter, Methodenabweichung, Klartext-Workflow Upload→Einreichen→Prüfen→Freigabe→Veröffentlichen, falsche Prüfsumme, Rückfall auf verschlüsselt), Seiten-Render per synthetischer Sitzung.
