-- Reichweite und Nutzung (ADR-PUBLIC-004): aggregierte Tageszähler, additiv. Keine IP, kein Referer, kein User-Agent, keine Suchtexte.
CREATE TABLE IF NOT EXISTS usage_daily (
  day DATE NOT NULL,
  metric VARCHAR(16) NOT NULL,
  area VARCHAR(12) NOT NULL DEFAULT '',
  n INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (day, metric, area)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
