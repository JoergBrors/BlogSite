-- P3/P2: Freigabe- und Veröffentlichungsablauf. Der Server hält weiterhin nur Chiffrate privater Entwürfe;
-- Hashes beziehen sich auf das kanonische Markdown-Manifest, das lokal berechnet wird.
ALTER TABLE drafts
  ADD COLUMN IF NOT EXISTS manifest_hash       CHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS submitted_version   INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS approved_hash       CHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS approved_by         VARCHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS approved_version    INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS published_article_id INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS published_by        VARCHAR(64) NULL,
  ADD KEY IF NOT EXISTS ix_drafts_status (status, updated_at);
