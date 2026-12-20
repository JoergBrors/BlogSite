# ADR-AGENT-002 – Externe Job-Verarbeitung
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: nicht implementiert, sofern nicht anders vermerkt

Basis ist die vorhandene Job-Schnittstelle (Lease, Fencing, Idempotenz; Migration 005, [ADR-INFRA-005](ADR-INFRA-005-strato-hosting-and-agent-scheduling.md)). Sie wird um die Connect-Authentifizierung erweitert, nicht dupliziert.
- Abholen (`claim`, Long-Poll ≤ 25 s ohne Dauerprozess auf STRATO), Reservieren mit Lease und Fencing-Token, Heartbeat/Status, Ergebnis mit Idempotenzschlüssel, Wiederholung mit Backoff, Abbruch durch Admin, Zeitüberschreitung gibt den Job frei, doppelte Verarbeitung wird durch Fencing verhindert.
- Zeitplan: kein HTTP-Cron; Planung durch den Agent oder STRATO-Cron per CLI ([ADR-INFRA-005](ADR-INFRA-005-strato-hosting-and-agent-scheduling.md)).
- Größen- und Rate-Limits je Verbindung. Ergebnisse sind age-verschlüsselt, wenn privat.

## Fortschreibung (autonome Agenten, Dezember 2026)

**Abgelöst für den Abrufweg:** Es gibt kein zentrales Einreihen, Beanspruchen (Claim) und keinen Scheduler-Tick mehr. Läufe entstehen im Agenten (Lauf-Identität, Lease/Wiederholung lokal) und werden gepusht (ADR-AGENT-004). Fencing und Idempotenz bleiben als Konzept: serverseitig über die Lauf-Identität (ADR-CONNECT-009). Rückbau in Slice 5 (Migration 018). Siehe [ADR-AGENT-003](ADR-AGENT-003-autonomous-agents.md).
