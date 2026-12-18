-- Mehrsprachigkeit (ADR-I18N-001): jede Sprachfassung ist eine eigene Zeile in articles.
-- lang: de|en. translation_group verknüpft die Fassungen desselben Artikels (Schlüssel aus dem Frontmatter translation).
-- Der Slug ist nur noch je Sprache eindeutig. Wiederholbar (IF [NOT] EXISTS), damit ein abgebrochener Lauf nachgeholt werden kann.
ALTER TABLE articles
  ADD COLUMN IF NOT EXISTS lang CHAR(2) NOT NULL DEFAULT 'de' AFTER slug,
  ADD COLUMN IF NOT EXISTS translation_group VARCHAR(120) NULL AFTER lang;
ALTER TABLE articles DROP INDEX IF EXISTS uq_articles_slug;
ALTER TABLE articles
  ADD UNIQUE KEY IF NOT EXISTS uq_articles_lang_slug (lang, slug),
  ADD KEY IF NOT EXISTS ix_articles_group (translation_group),
  ADD KEY IF NOT EXISTS ix_articles_lang_list (lang, status, kind, published_at);
