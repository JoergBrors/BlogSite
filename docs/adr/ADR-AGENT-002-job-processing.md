# ADR-AGENT-002 – Externe Job-Verarbeitung
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: nicht implementiert, sofern nicht anders vermerkt

Basis ist die vorhandene Job-Schnittstelle (Lease, Fencing, Idempotenz; Migration 005, [ADR-INFRA-005](ADR-INFRA-005-strato-hosting-and-agent-scheduling.md)). Sie wird um die Connect-Authentifizierung erweitert, nicht dupliziert.
- Abholen (`claim`, Long-Poll ≤ 25 s ohne Dauerprozess auf STRATO), Reservieren mit Lease und Fencing-Token, Heartbeat/Status, Ergebnis mit Idempotenzschlüssel, Wiederholung mit Backoff, Abbruch durch Admin, Zeitüberschreitung gibt den Job frei, doppelte Verarbeitung wird durch Fencing verhindert.
- Zeitplan: kein HTTP-Cron; Planung durch den Agent oder STRATO-Cron per CLI ([ADR-INFRA-005](ADR-INFRA-005-strato-hosting-and-agent-scheduling.md)).
- Größen- und Rate-Limits je Verbindung. Ergebnisse sind age-verschlüsselt, wenn privat.
