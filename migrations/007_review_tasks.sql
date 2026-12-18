-- P4: Prüfaufgaben für eingegangene Agenten-Ergebnisse. Der Server kennt nur neutrale Kennungen; Inhalte bleiben age-Chiffrat.
CREATE TABLE IF NOT EXISTS review_tasks (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  result_id   BIGINT UNSIGNED NOT NULL,
  agent_id    INT UNSIGNED NOT NULL,
  state       ENUM('open','adopted','dismissed') NOT NULL DEFAULT 'open',
  resolved_by VARCHAR(64) NULL,
  resolved_at DATETIME NULL,
  draft_id    CHAR(26) NULL,                 -- Entwurf, der aus dem Ergebnis übernommen wurde
  dismiss_code VARCHAR(20) NULL,             -- fester Code, kein Freitext
  created_at  DATETIME NOT NULL,
  UNIQUE KEY uq_task_result (result_id),
  KEY ix_task_state (state, created_at),
  CONSTRAINT fk_task_result FOREIGN KEY (result_id) REFERENCES agent_results(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO review_tasks (result_id, agent_id, created_at) SELECT id, agent_id, created_at FROM agent_results;
