-- Ein Fakt kann durch mehrere Belege gestuetzt sein (gleicher Fakt aus mehreren Eintraegen/Dokumenten). Additiv.
CREATE TABLE IF NOT EXISTS fact_evidence (
  fact_id     BIGINT UNSIGNED NOT NULL,
  evidence_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (fact_id, evidence_id),
  KEY ix_fe_evidence (evidence_id),
  CONSTRAINT fk_fe_fact FOREIGN KEY (fact_id) REFERENCES technical_facts(id) ON DELETE CASCADE,
  CONSTRAINT fk_fe_evidence FOREIGN KEY (evidence_id) REFERENCES evidence_records(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO fact_evidence (fact_id, evidence_id) SELECT id, evidence_id FROM technical_facts WHERE evidence_id IS NOT NULL AND evidence_id IN (SELECT id FROM evidence_records);
