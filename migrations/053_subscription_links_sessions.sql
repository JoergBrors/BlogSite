-- Verwaltungslink aus der Mail gilt nur einmal (ADR-PUBLIC-007): verbrauchte Links und kurze Sitzungen danach. Es werden nur Prüfwerte gespeichert, keine Adresse im Klartext.
CREATE TABLE IF NOT EXISTS subscription_links_used (
  link_sha CHAR(64) NOT NULL PRIMARY KEY,
  uses TINYINT UNSIGNED NOT NULL DEFAULT 1,
  used_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS subscription_sessions (
  sess_sha CHAR(64) NOT NULL PRIMARY KEY,
  email_sha CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  KEY ix_ss_exp (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
