-- ADR-UX-006: Betriebsmesswerte der Runtimes (nur technische Zahlen, keine Inhalte). Rohwerte 7 Tage, Stundenaggregate 90 Tage; Bereinigung beim Synchronisieren. Additiv.
CREATE TABLE IF NOT EXISTS runtime_metrics (
  connection_id INT UNSIGNED NOT NULL,
  ts            DATETIME NOT NULL,
  cpu_pct       TINYINT UNSIGNED NULL,
  mem_pct       TINYINT UNSIGNED NULL,
  disk_pct      TINYINT UNSIGNED NULL,
  running_jobs  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  outbox_pending INT UNSIGNED NOT NULL DEFAULT 0,
  outbox_failed  INT UNSIGNED NOT NULL DEFAULT 0,
  uptime_s      INT UNSIGNED NULL,
  PRIMARY KEY (connection_id, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS runtime_metrics_hourly (
  connection_id INT UNSIGNED NOT NULL,
  hour          DATETIME NOT NULL,
  samples       INT UNSIGNED NOT NULL DEFAULT 0,
  cpu_sum       INT UNSIGNED NOT NULL DEFAULT 0,
  cpu_max       TINYINT UNSIGNED NOT NULL DEFAULT 0,
  mem_sum       INT UNSIGNED NOT NULL DEFAULT 0,
  mem_max       TINYINT UNSIGNED NOT NULL DEFAULT 0,
  disk_max      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  jobs_max      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  outbox_max    INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (connection_id, hour)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
