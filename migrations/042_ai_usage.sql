-- Slice F (ADR-AI-003/004): gemessene KI-Nutzung je Ergebnis. Fehlende Werte bleiben NULL (fehlend != 0); Schaetzungen sind eigene Spalten.
CREATE TABLE IF NOT EXISTS ai_usage (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  job_id BIGINT UNSIGNED NOT NULL,
  agent_id BIGINT UNSIGNED NOT NULL,
  ai_mode VARCHAR(12) NOT NULL,            -- live | rules | reuse (rules/reuse = kein Provideraufruf)
  cost_cents INT UNSIGNED NULL,            -- vom Provider gemessen; NULL = unbekannt
  tokens_estimated INT UNSIGNED NULL,      -- Schaetzung des Context Builders, nie als gemessen behandeln
  items_in_context SMALLINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_ai_usage_job (job_id),
  KEY ix_ai_usage_created (created_at, ai_mode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
