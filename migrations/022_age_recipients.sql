-- ADR-UX-005: Verwaltung öffentlicher age-Empfängerschlüssel (nur öffentliche Schlüssel; private Schlüssel bleiben außerhalb von STRATO). Additiv.
CREATE TABLE IF NOT EXISTS age_recipients (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(60) NOT NULL,
  public_key  VARCHAR(80) NOT NULL,
  fingerprint CHAR(16) NOT NULL,
  status      ENUM('active','retired') NOT NULL DEFAULT 'active',
  created_by  VARCHAR(64) NULL,
  created_at  DATETIME NOT NULL,
  UNIQUE KEY uq_recipient_name (name),
  UNIQUE KEY uq_recipient_key (public_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
