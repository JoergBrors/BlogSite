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

## Nachtrag 2026-12-27: Komponenten (Agent-Läufe) folgen der Richtlinie
Jede Komponente hat die Einstellung `delivery` (`plain` | `encrypted`). Fehlt sie (ältere Komponenten), gilt `encrypted`. Neue Komponenten (Assistent und Experten-Formular) bekommen das Häkchen „Ergebnisse mit age verschlüsseln“ **standardmäßig aus, wenn die Richtlinie „Agent-Ergebnis übernehmen“ Klartext erlaubt** (wie bei normalen Blog-Einträgen), sonst an.
- Klartext-Komponenten brauchen keinen Empfängerschlüssel; Gesundheitsprüfung und Assistent verlangen ihn dann nicht.
- Der Agent liefert bei `delivery=plain` den Text unverschlüsselt (`plaintext_b64`). BlogSite nimmt ihn **nur an, solange die Richtlinie Klartext erlaubt** und die aktuelle Version der Komponente `delivery=plain` hat; sonst `422 plaintext_not_allowed`. Wird die Verschlüsselung in der Richtlinie wieder eingeschaltet, endet die Klartext-Zustellung sofort serverseitig.
- Klartext-Ergebnisse gehen weiter nur in die Prüfung, Komponenten veröffentlichen nie. Private Inhalte gehören nur in verschlüsselte Komponenten.
- Tests: `AgentPushTest::testComponentPlainDeliveryFollowsEncryptionPolicy`, `ConfigServiceTest::testDeliveryOptionFromFormAndValidation`, Agent `scheduler.test.mjs` und `probe-mcp-inventory.test.mjs`.
