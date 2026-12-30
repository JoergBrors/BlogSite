# Komponenten-Vorlagen (Recherche als JSON)

Eine Recherche lässt sich als **eine JSON-Datei** exportieren, importieren und zur Veröffentlichung einreichen (ADR-RESEARCH-004). Die Datei enthält die Komponente (Aufgabe, Anweisungen, Recherche-Profil, Zeitplan, Limits) und die **eingebetteten Catalogs mit allen Quellen**. Sie enthält **nie** Zugangsdaten, KI-Anbieter, Modell, Empfängerschlüssel, MCP-Werkzeuge oder Zuweisungen.

## Ablauf in der Oberfläche
1. **Export:** Detailseite einer Recherche-Komponente → „Als Vorlage exportieren (JSON)“. Oder unter *Komponenten → Vorlagen* die **leere Vorlage mit Beschreibung aller Felder** herunterladen (Block `_hilfe`, geeignet für ein LLM).
2. **Prüfen:** *Komponenten → Vorlagen* → Datei hochladen oder JSON einfügen → „Prüfen“. Angezeigt werden Prompt, Catalogs, Quellen und die externen Hosts.
3. **Lokal importieren:** legt Komponente und (optional) Catalogs an. Catalogs und Quellen bleiben **deaktiviert**, die Komponente ist nicht zugewiesen (außer die Runtime wird gewählt). Bereits vorhandene Catalog-IDs werden nie überschrieben.
4. **Einreichen:** speichert die geprüfte Vorlage zur Freigabe (höchstens 5 offene je Person, keine Duplikate). Ein **Administrator** liest Prompt und Quellen und entscheidet: Catalogs importieren, KI-Anbieter (Profil), Zustellung, Empfänger, Runtime-Zuweisung – oder lehnt mit Begründung ab. Jede Aktion wird im Audit protokolliert.

Rollen: Export/Import/Einreichen = `workload.manage`; Freigeben/Ablehnen = `admin`.

## Format
Vollständiges Schema: [src/schemas/component-template.schema.json](../src/schemas/component-template.schema.json). Kurzfassung:

```json
{
  "kind": "blogsite.component-template",
  "schemaVersion": 1,
  "template": { "id": "security.tagesradar", "name": "…", "version": "1.0.0", "description": "…", "author": "…", "license": "CC0-1.0", "tags": ["security"] },
  "component": {
    "type": "research", "name": "…", "task": "eine Zeile", "instructions": "Prompt (≤ 8000 Zeichen)",
    "research": { "type": "security", "depth": "detail", "period": "24h", "mode": "adaptive", "output": "report", "budgetEur": 1, "deepLinks": false },
    "catalogs": ["meine.quellen"], "schedule": { "kind": "manual" }, "delivery": "plain", "maxCostEur": 1, "maxRuntimeSeconds": 300
  },
  "catalogs": [ { "id": "meine.quellen", "name": "…", "category": "security", "visibility": "public", "sources": [ { "id": "feed", "name": "…", "type": "rss", "url": "https://…", "trust": "official", "enabled": false, "rules": {} } ], "processing": [ { "type": "fetch" }, { "type": "parse" } ], "policy": { "reviewRequired": true, "autoPublish": false } } ]
}
```

## Regeln für Autoren und LLMs
- Nur gültiges JSON; `kind` und `schemaVersion` unverändert; alle Quell-URLs `https://` und **real** (keine erfundenen Adressen); `enabled` immer `false`.
- Keine Schlüssel, Tokens, Passwörter, Skripte (werden abgelehnt), keine unbekannten Felder (werden abgelehnt).
- Der Prompt nennt Rolle, Datengrundlage (nur Catalog-Daten, keine Websuche), verbindliche Gliederung, Bewertung und Regeln („erfinde nichts“, Fehlendes = unbekannt, Quellen mit Link).
- Veröffentlicht wird nie automatisch: KI-Texte durchlaufen weiter die Freigabe.

Grenzen: Version 1 unterstützt nur `component.type = research`. Die Vorlage ist nicht signiert; Vertrauen entsteht durch die Prüfung des Administrators.
