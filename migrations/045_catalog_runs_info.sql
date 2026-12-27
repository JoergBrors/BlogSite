-- Status und Warteschlange (ADR-CATALOG-017): Lookup-Statistik des Agents je Lauf (JSON: Kennungen, offen, abgerufen). Nur additiv.
ALTER TABLE catalog_runs ADD COLUMN IF NOT EXISTS info VARCHAR(300) NULL;
