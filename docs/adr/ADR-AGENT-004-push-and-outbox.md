# ADR-AGENT-004 – Push-Kommunikation und Outbox
Status: vorgeschlagen (2026-12-20)

## Entscheidung
1. **Der Agent initiiert jede Verbindung** (ausgehend, HTTPS, Connect-Signatur nach ADR-CONNECT-002). BlogSite verbindet sich nie zum Agenten; Steuerbefehle werden in der Antwort auf `sync` ausgeliefert (ADR-AGENT-007).
2. **Outbox:** Jedes zu übertragende Ereignis und Ergebnis wird **zuerst** lokal und dauerhaft gespeichert (SQLite, `synchronous=FULL`) und danach gesendet. „Übertragen“ gilt erst, wenn BlogSite den Empfang mit einer **Empfangsbestätigung** (`receipt`, `stored: true`) quittiert hat, nachdem die Daten dauerhaft in der Datenbank liegen.
3. **Wiederholung:** exponentielles Backoff mit Jitter (Basis 30 s, Faktor 2, Deckel 1 h, ±25 % Jitter). `429` beachtet `Retry-After`; `5xx`/Netzwerkfehler sind wiederholbar; `4xx` außer 408/409(Duplikat)/429 sind endgültig und werden als „Übertragung fehlgeschlagen“ angezeigt (manuelle Wiederholung möglich).
4. **Reihenfolge:** Ereignisse eines Laufs werden in Reihenfolge übertragen; das Ergebnis nach dem Start-Ereignis. Ein Lauf blockiert andere Agenten nicht.
5. **Grenzen:** Ergebnisgröße je Lauf ≤ 8 MiB Chiffrat (Server: 12 MiB Request); Outbox gesamt standardmäßig ≤ 200 MiB, Aufbewahrung übertragener Einträge 7 Tage, nicht übertragener 30 Tage. Bei vollem Speicher werden **keine neuen Läufe** gestartet; vorhandene Ergebnisse werden nie stillschweigend verworfen.
6. **Datenschutz:** Ergebnisse liegen ab Erzeugung nur als age-Chiffrat vor (Empfänger aus der Definition); Klartext wird nie persistiert. Ereignisse enthalten nur neutrale Codes und Zähler, keine Inhalte.
7. **Idempotenz:** Siehe ADR-CONNECT-009; wiederholte Übertragung liefert dieselbe Bestätigung.

Verwandt: [ADR-AGENT-005](ADR-AGENT-005-local-job-store.md), [ADR-CONNECT-009](ADR-CONNECT-009-agent-registration-push.md), [ADR-SEC-001](ADR-SEC-001-Security-Architecture.md).
