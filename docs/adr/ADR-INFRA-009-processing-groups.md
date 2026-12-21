# ADR-INFRA-009 – Verarbeitungsgruppen
Status: vorgeschlagen (2026-12-21)

## Entscheidung
- Tabellen `processing_groups`, `group_runtimes`, `queues`. Eine Gruppe verbindet Runtimes mit einer Queue; die Runtime erhält nur ihre Queues im Desired-Paket (ohne Secrets).
- Neue Queue nur bei unterschiedlicher Sicherheitsgrenze. Ausfall einer Runtime: andere Runtimes der Gruppe übernehmen (Visibility-Timeout).
