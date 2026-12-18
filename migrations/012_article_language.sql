-- Mehrsprachigkeit (ADR-I18N-001): jede Sprachfassung ist eine eigene Zeile in articles.
-- lang: de|en. translation_group verknüpft die Fassungen desselben Artikels (optional, Schlüssel aus dem Frontmatter (translation)).
-- Der Slug ist nur noch je Sprache eindeutig.
ALTER TABLE articles
  ADD COLUMN lang CHAR(2) NOT NULL DEFAULT 'de' AFTER slug,
  ADD COLUMN translation_group VARCHAR(120) NULL AFTER lang,
  DROP INDEX uq_articles_slug,
  ADD UNIQUE KEY uq_articles_lang_slug (lang, slug),
  ADD KEY ix_articles_group (translation_group),
  ADD KEY ix_articles_lang_list (lang, status, kind, published_at);
