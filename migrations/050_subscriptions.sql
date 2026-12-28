-- E-Mail-Abonnements fuer veroeffentlichte Artikel (ADR-PUBLIC-007): Double-Opt-in, Token nur als Hash, Abmeldung loescht die Zeile.
CREATE TABLE IF NOT EXISTS subscriptions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(500) NOT NULL,          -- verschluesselt (libsodium secretbox), nie Klartext
  email_sha CHAR(64) NOT NULL,          -- HMAC-SHA256 der Adresse (Suche/Eindeutigkeit), nicht umkehrbar ohne Geheimnis
  area VARCHAR(12) NOT NULL,
  lang CHAR(2) NOT NULL DEFAULT 'de',
  token_hash CHAR(64) NOT NULL,
  status VARCHAR(8) NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL,
  confirmed_at DATETIME NULL,
  UNIQUE KEY uq_sub (email_sha, area),
  KEY ix_sub_area (area, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_sent (
  subscription_id INT UNSIGNED NOT NULL,
  article_id INT UNSIGNED NOT NULL,
  sent_at DATETIME NOT NULL,
  PRIMARY KEY (subscription_id, article_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
