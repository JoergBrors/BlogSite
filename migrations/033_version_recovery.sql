-- Wiederherstellung erzeugt eine NEUE Version und vermerkt die Quelle (ADR-UX-009). Additiv.
ALTER TABLE article_versions ADD COLUMN IF NOT EXISTS restored_from INT UNSIGNED NULL;
