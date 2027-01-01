-- Administrative Reenrichment-Läufe (ADR-CATALOG-031, M2): Auftrag, Scope, Modus, Budget und gemeldete Zähler. Keine Inhalte, keine Zugangsdaten.
-- Additiv und idempotent. Ausführung nur am Agent (Befehl enrichment.run); der Server ruft nichts ab. Zeiten UTC.
CREATE TABLE IF NOT EXISTS enrichment_runs (
    id            CHAR(26)     NOT NULL PRIMARY KEY,
    catalog_key   VARCHAR(60)  NOT NULL,
    mode          VARCHAR(16)  NOT NULL,
    scope         TEXT         NOT NULL,
    budget        TEXT         NOT NULL,
    state         VARCHAR(12)  NOT NULL DEFAULT 'queued',
    idem_key      CHAR(64)     NOT NULL,
    connection_id INT          NULL,
    command_id    VARCHAR(40)  NULL,
    created_by    VARCHAR(64)  NOT NULL,
    counters      TEXT         NULL,
    created_at    DATETIME     NOT NULL,
    finished_at   DATETIME     NULL,
    KEY ix_er_catalog (catalog_key, created_at),
    KEY ix_er_idem (idem_key, state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
