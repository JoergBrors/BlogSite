-- ADR-AGENT-009 / ADR-AI-008: gemessene Token je Ergebnis (vom Anbieter gemeldet), getrennt von der Schaetzung. NULL = nicht gemeldet.
ALTER TABLE ai_usage
  ADD COLUMN IF NOT EXISTS tokens_in INT UNSIGNED NULL AFTER tokens_estimated,
  ADD COLUMN IF NOT EXISTS tokens_out INT UNSIGNED NULL AFTER tokens_in,
  ADD COLUMN IF NOT EXISTS out_limit INT UNSIGNED NULL AFTER tokens_out;
