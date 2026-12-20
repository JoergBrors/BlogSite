# ADR-PLATFORM-007 – Rollen und Berechtigungen
Status: vorgeschlagen (2026-12-20), ergänzt ADR-AGENT-003; siehe ADR-PLATFORM-001

## Entscheidung
Erweiterung von ADR-IAM-001-010 (kein zweites Rollensystem). Neue App Roles: `BlogSite.RuntimeAdmin`, `BlogSite.WorkloadAdmin`, `BlogSite.Operator`, `BlogSite.McpAdmin`, `BlogSite.SecurityAdmin`, `BlogSite.Viewer`. `BlogSite.Admin` bleibt Platform Administrator; `BlogSite.Auditor` bleibt. Redaktionelle Rollen unverändert; der Admin erhält weiterhin keine redaktionellen Rechte (ADR-IAM-003).
Berechtigungen gelten auf Plattformebene und, über `runtime_users`, je Runtime (Runtime Administrator, Workload Administrator, Operator, Viewer). Ein Benutzer verwaltet nur Runtimes, für die er ausdrücklich berechtigt ist. Deny by default; die Matrix ist als ausführbarer Test hinterlegt.

## Fortschreibung (2026-12-20)
Runtime-spezifische Rollen (Runtime/Workload/Provider/MCP/Security Administrator, Operator, Auditor, Viewer) gelten je Runtime und optional je Workload; Details in ADR-IAM-014.
