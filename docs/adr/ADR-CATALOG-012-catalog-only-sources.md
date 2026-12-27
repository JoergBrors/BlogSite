# ADR-CATALOG-012 – Catalogs als einzige externe Informationsquelle
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Recherchekomponenten beziehen externe Informationen **ausschließlich** über freigegebene Catalogs. Entfallen: `definition.sources`, Websuche (`webSearch`), Recherche-MCP-Tools als Quelle, `@source`-Zeilen, Host-Allowlist je Komponente, `catalogMode` (`combine`/`replace`).
- **Keine Migration** bestehender Komponenten (Entscheidung des Betreibers 2026-12-27): Altfelder werden von API und Agent-Validierung abgelehnt bzw. beim Speichern verworfen; frühere Versionen bleiben unverändert als Historie. Bestehende Komponenten mit Quellen verlieren diese beim nächsten Speichern und benötigen eine Catalog-Zuordnung.
- Legitime redaktionelle MCP-Funktionen und das MCP-Gateway bleiben, dürfen aber die Quellenrichtlinien nicht umgehen (keine Recherche-Quelle ohne Catalog).
- Supersedes: ADR-CATALOG-008 (Modus combine/replace), Quellen-/Websuche-Teile älterer Komponenten-ADRs.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).
