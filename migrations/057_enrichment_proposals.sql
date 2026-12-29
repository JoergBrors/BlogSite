-- Änderungsvorschläge (z. B. über MCP) für globale Profile und Catalog-Definitionen (ADR-CATALOG-026): wirken erst nach Freigabe durch einen Menschen.
CREATE TABLE IF NOT EXISTS enrichment_proposals (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  kind       VARCHAR(10) NOT NULL,
  target     VARCHAR(60) NOT NULL,
  payload    MEDIUMTEXT NOT NULL,
  note       VARCHAR(300) NOT NULL DEFAULT '',
  proposer   VARCHAR(64) NOT NULL DEFAULT '',
  status     VARCHAR(10) NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL,
  decided_at DATETIME NULL,
  decided_by VARCHAR(64) NULL,
  KEY idx_prop_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
