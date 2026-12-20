# ADR-AGENT-006 – Offline-Betrieb und Wiederherstellung
Status: vorgeschlagen (2026-12-20)

## Entscheidung
1. **Ausführungsfreigabe (Grant):** BlogSite liefert in jeder erfolgreichen `sync`-Antwort `grant.valid_until` (UTC). Standard 72 Stunden ab letzter erfolgreicher Bestätigung, einstellbar 1–168 Stunden (Admin). Der Agent speichert den Wert lokal und führt Läufe nur aus, solange `now < valid_until`.
2. **Ablauf:** Nach Ablauf werden **keine neuen kostenpflichtigen Läufe** gestartet (Provider ≠ `mock`, Kostenlimit > 0 oder externe Tool-Aufrufe). Bereits laufende Läufe dürfen enden. Geplante Fenster, die während des Ablaufs fällig wären, werden gemäß Nachholregel nach erfolgreicher erneuter Bestätigung behandelt. Ergebnisse und Outbox bleiben erhalten und werden nach Wiederverbindung übertragen.
3. **Widerruf:** `401/403` mit Widerrufsstatus beendet Scheduler und Outbox sofort (kein Senden, keine neuen Läufe) und zeigt „Verbindung widerrufen“; lokale Daten bleiben bis zur Entscheidung des Benutzers erhalten.
4. **Serverausfall:** Netzwerk-/5xx-Fehler lassen den Scheduler unberührt; nur der Grant begrenzt die Offline-Dauer. Heartbeats und Status werden nachgeholt, sobald der Server antwortet.
5. **Uhr:** Der Scheduler nutzt Wanduhr (UTC) für Fenster und eine monotone Uhr für Wartezeiten. Springt die Uhr rückwärts, entstehen keine Doppelläufe (Lauf-Identität). Weicht die Serverzeit um mehr als 5 Minuten ab (`time_window`), meldet der Agent „Uhrzeit prüfen“.
6. **Neustart:** Zeitplan, Definitionen, Läufe und Outbox sind in SQLite; nach Neustart gilt Wiederherstellung aus ADR-AGENT-005 (Nr. 7). Kontrolliertes Beenden (SIGTERM) wartet bis zu 20 s auf den laufenden Lauf, sonst wird er beim nächsten Start als `interrupted` wiederholt.
7. **Health Check:** `/healthz` meldet Scheduler-Schleife (Zeit des letzten Schritts), Datenbank und letzte erfolgreiche Synchronisation; „unhealthy“ bei stehender Schleife (> 3 Minuten).

Verwandt: [ADR-AGENT-003](ADR-AGENT-003-autonomous-agents.md), [ADR-AGENT-004](ADR-AGENT-004-push-and-outbox.md), [ADR-CONNECT-006](ADR-CONNECT-006-certificate-lifecycle.md).
