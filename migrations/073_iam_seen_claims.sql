-- Zentrales IAM (ADR-IAM-016): bei Anmeldungen ermittelte, nicht zuordenbare Entra-App-Rollenwerte (nur der Wert, keine Person). Additiv und idempotent.
CREATE TABLE IF NOT EXISTS iam_seen_claim (
  claim      VARCHAR(64) NOT NULL PRIMARY KEY,
  first_seen DATETIME NOT NULL,
  last_seen  DATETIME NOT NULL,
  logins     INT UNSIGNED NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
