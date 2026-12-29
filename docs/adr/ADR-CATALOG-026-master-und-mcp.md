# ADR-CATALOG-026 – Zentrale Anreicherung als Master, MCP-Zugriff, dynamisches Hilfe-Paket

Status: angenommen (Entscheidung des Betreibers), ergänzt ADR-CATALOG-024/025.

## Entscheidung
- **Master:** Globale Profile (ADR-025) sind die Master. „Regeln aus Catalogs zu Master-Profilen machen“ (Seite Anreicherung) legt je Regel ohne Verweis ein Profil an (gleiche Regeln teilen eines) und setzt den Verweis. Regel, Hosts und Aktivstatus im Catalog bleiben unverändert; es entstehen neue Catalog-Versionen (Rollback möglich).
- **MCP lesend:** `enrichment_list_profiles`, `enrichment_get_profile`, `catalog_list`, `catalog_get` (Scope `articles:read`). Catalogs sind nur lesbar, wenn sie `public` sind; private nie.
- **MCP schreibend = Vorschlag:** `enrichment_propose_profile`, `catalog_propose_change` (Scope `drafts:write`, standardmäßig ausgeschaltet) speichern nur einen geprüften Vorschlag (`enrichment_proposals`, Migration 057). Wirksam wird er erst, wenn ein Mensch ihn auf der Seite „Anreicherung“ übernimmt; Catalog-Vorschläge laufen über den Import-Modus „Aktualisieren“ (neue Quellen/Regeln deaktiviert). Das entspricht „Agenten/MCP veröffentlichen nie“ und ist bewusst keine Direktänderung. Höchstens 20 offene Vorschläge je Absender, 100 KB je Vorschlag.
- **Hilfe-Paket (ZIP)** wird bei jedem Abruf aus Code und Bestand erzeugt: `06-anreicherung-v2.md` (Regeltypen, Felder, Operatoren, MCP-Werkzeuge), V2-Leervorlage und -Beispiel, V2-Schema, `profile/<id>.json` je aktuellem Profil, `stand.json`. Es enthält Profile (Konfiguration, keine Zugangsdaten); eigene Profile sind damit öffentlich abrufbar, wie das ZIP selbst.

## Grenzen
Keine direkte Schreibfreigabe per MCP; kein Diff-Viewer für Vorschläge (Anzeige als Text); Legacy-`source.lookup` von V1 wird nicht migriert.
