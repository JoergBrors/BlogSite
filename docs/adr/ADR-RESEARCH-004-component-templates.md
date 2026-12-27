# ADR-RESEARCH-004 – Komponenten-Vorlagen: Export, Import, Einreichung
Status: angenommen (2026-12-27)

## Kontext
Recherchen (Prompt, Profil, Catalogs mit Quellen) sollen teilbar werden, ohne Geheimnisse, Provider oder Laufzeit-Zuweisungen weiterzugeben, und von Dritten (auch per LLM) erstellbar sein.

## Entscheidung
- Ein Format `blogsite.component-template` (schemaVersion 1): Komponente + eingebettete Catalogs. **Streng validiert** (`ComponentTemplate::parse`): unbekannte Felder, Provider/Modell/Empfänger/Tools, Schlüssel- oder Skriptfelder, Nicht-https-URLs werden abgelehnt; dieselben Regeln wie beim Anlegen (`ConfigService::validateDefinition`, `CatalogSchema::validate`).
- **Import aktiviert nie:** Quellen `enabled=false`, Catalog deaktiviert, Komponente nicht zugewiesen, Review Pflicht. Vorhandene Catalog-IDs werden nicht überschrieben.
- **Einreichung → Freigabe:** Tabelle `component_submissions` (Migration 043); Entscheidung nur durch Rolle `admin`, mit Auswahl von Catalog-Import, Provider-Profil, Zustellung, Empfänger und Runtime. Audit je Aktion; Limits: höchstens 5 offene je Person, keine doppelten offenen Einreichungen, 300 KB je Vorlage.
- Beschreibung aller Felder und Regeln für LLMs im Block `_hilfe` jeder exportierten Datei sowie als JSON Schema (`docs/schemas/component-template.schema.json`); leere Vorlage per Download.

## Folgen
Prompt-Text und Quellen einer fremden Vorlage sind unvertrauenswürdig: der Administrator sieht beides vollständig plus die externen Hosts vor der Freigabe. Keine Signatur/Lieferketten-Prüfung in v1. Nur `research` unterstützt. Tests: `ComponentTemplateTest`.
