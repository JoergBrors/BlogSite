# Runtime Health Protocol V2 – Bericht (Stand 2027-01-01)

Entscheidung: [ADR-CONNECT-021](adr/ADR-CONNECT-021-runtime-health-protocol-v2.md). Nichts davon ist produktiv aktiviert, deployt oder als Agent-Release veröffentlicht.

## Ursache des Befunds (`RUNTIME_UNAVAILABLE – 1 gekoppelt, keine erreichbar`)
- **Im Code bestätigt:** `Diagnostics::engineering()` zählte als „erreichbar“ nur `health === 'online'`. `AgentPush::health()` liefert `online` nur bei Scheduler `running` **und** ohne fehlgeschlagene Übertragung (`outbox_failed`), Heartbeat höchstens 180 s alt, Zertifikat gültig, Verbindung nicht pausiert. Jeder andere Zustand (`error`, `offline`, `paused`, `unsynced`, `cert_expired`) ergab dieselbe Meldung ohne Grund. Auch die Zuweisung von Engineering-Aufträgen nahm die erste „aktive“ Verbindung, ohne Erreichbarkeit oder Fähigkeit zu prüfen.
- **Nicht bestätigt:** welcher dieser Gründe bei `strato-srv` zutraf (ohne Produktivdaten nicht feststellbar). Naheliegend sind eine fehlgeschlagene Übertragung, ein Heartbeat über 180 s (zum Beispiel während des Deploys) oder ein nicht laufender Scheduler. Die neue Diagnose zeigt den Grund an. Eine Umstellung auf all-in-one oder eine Neukopplung war nicht nötig und wurde nicht vorgenommen.

## Was geändert wurde
| Bereich | Änderung |
|---|---|
| Bewertung | `src/Connect/RuntimeAssessment.php`, `src/Connect/Capabilities.php` (neu); genutzt von MCP-Diagnose, Engineering-Zuweisung, Quellenprüfung, Cockpit, JSON-Export |
| Diagnose | `Diagnostics::engineering()`: Zähler (gekoppelt, erreichbar, kompatibel, geeignet, ausführungsbereit), Grund je Runtime, Heartbeat-Alter, Empfehlung; Zustände `RUNTIME_UNAVAILABLE`/`VERSION_MISMATCH` bleiben als Oberbegriffe |
| Zuweisung | `EngineeringTools::runtime($need)` wählt die bereite Runtime mit dem frischesten Heartbeat; sonst Fehler `no_runtime` mit Gründen |
| Protokoll | `AgentPush::sync` (V2-Felder hin und zurück, Delta über `healthRev`), `overview($only)` begrenzt die Aufbereitung auf die eigene Verbindung |
| Migration | `070_runtime_health.sql` (additiv, idempotent; neue Spalten in `connect_runtime`) |
| Agent | `agent/src/runtime-health.mjs` (Fähigkeiten, Komponenten, Revision, Takt mit Backoff und Jitter), Einbindung in `push.mjs`/`runtime.mjs`, Anzeige im lokalen Cockpit (`ui.mjs`) |
| Cockpit | Abschnitt „Bereitschaft und Gesundheit“ je Runtime, `/admin/cockpit/diagnose.json` (ohne Zugangsdaten) |

## Kompatibilität
| Kombination | Verhalten |
|---|---|
| alter Agent (0.2.6 und früher) + neuer Server | Bewertung über `commands`/Version; ohne Meldung `CAPABILITY_UNKNOWN`; Engineering nur ab 0.2.7 als „abgeleitet“ |
| Agent 0.2.7 + neuer Server | meldet `commands`; volle Engineering-Bewertung, keine V2-Felder (Health-Komponenten `unknown`) |
| neuer Agent (0.2.8) + alter Server | V2-Felder werden ignoriert, keine Fehlermeldung, Rückfall auf V1 |
| neuer Agent + neuer Server | V2 mit Delta, Takt und Bewertung in der Antwort |

## Tests (lokal ausgeführt)
PHPUnit gesamt 997 Tests, 7973 Assertions, ohne Fehler (neu: `RuntimeAssessmentTest`, `RuntimeHealthCockpitTest`, Erweiterungen in `AgentPushTest`, `EngineeringWorkflowTest`, `McpScopeManagementTest`); Agent 571/571 (neu: `runtime-health.test.mjs`), Runner 86/86, `lint-tokens` ok, `check-release-parity` ok (70 Migrationen). Abgedeckt: vollständiger Worker, Worker ohne Engineering-Fähigkeit, veralteter Heartbeat, Zeitabweichung, aktive Verbindung mit fehlgeschlagener Übertragung, Scheduler-Zustände, pausiert/widerrufen/Zertifikat, älterer Agent ohne Fähigkeitsmeldung, neueres Protokoll, manipulierte Health-/Fähigkeitsangaben, Delta, Takt/Backoff/Wiederverbindung, gleiche Gründe in Cockpit und Diagnose, Export ohne Zugangsdaten. Migration 070 wurde auf der Entwicklungsdatenbank angewendet (zwei additive Schritte: Migration und ein Spaltennachtrag nach Umbenennung in `runtime_caps`).

## Nicht geprüft / Grenzen
- Kein Lauf gegen die Produktion oder einen echten 0.2.8-Agent; kein Browser-E2E des Cockpits (Render-Test ohne Browser, kein Screenshot-Nachweis für Desktop/Mobile/Tastatur).
- Catalog-Abrufe nutzen die Bewertung noch nicht für die Zuweisung; Server-Version und Schema-Kompatibilität werden nicht an den Agent gemeldet; Provider-, HTML- und Knowledge-Gesundheit bleiben `unknown`; kein Update-Hinweis.
- Die Zuweisung wählt die bereite Runtime mit dem frischesten Heartbeat; eine Lastverteilung gibt es nicht.

## Rollout (jeder Schritt nur nach Freigabe)
Pull Request, CI, Merge; Server-Deploy (Migration 070 läuft automatisch, additiv); danach Agent 0.2.8 (Version anheben, Tag, Trockenlauf, Veröffentlichung, Pakete). Vor dem Agent-Release wirkt nur der Server-Teil.
