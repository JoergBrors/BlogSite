-- P5: Protokoll versendeter Benachrichtigungen (verhindert Doppelversand). Enthält keine Adressen und keine Inhalte.
CREATE TABLE IF NOT EXISTS notification_log (
  kind    VARCHAR(20) NOT NULL,          -- task_new | task_overdue
  ref     BIGINT UNSIGNED NOT NULL,      -- review_tasks.id
  sent_at DATETIME NOT NULL,
  PRIMARY KEY (kind, ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
