-- Generischer Faktenspeicher (ADR-CATALOG-031, M7): strukturierte Fakten aus Tabellen/Dokumenten mit Herkunft, Revisionen und Konfliktkennzeichen.
-- Additiv und idempotent. Fakten entstehen nur am Agent (deterministische Adapter) und nur für öffentliche Catalogs; keine Rohdokumente, keine Zugangsdaten.
-- Zeiten UTC. Der natürliche Schlüssel wird serverseitig aus dem Faktenschema des Catalogs neu gebildet (der Agent wird nicht vertraut).
CREATE TABLE IF NOT EXISTS catalog_facts (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    fact_id             CHAR(26)     NOT NULL,
    catalog_id          INT UNSIGNED NOT NULL,
    fact_type           VARCHAR(40)  NOT NULL,
    schema_version      SMALLINT     NOT NULL DEFAULT 1,
    natural_key         VARCHAR(190) NOT NULL,
    normalized          MEDIUMTEXT   NOT NULL,
    content_hash        CHAR(64)     NOT NULL,
    source_id           VARCHAR(40)  NOT NULL DEFAULT '',
    document_url_hash   CHAR(64)     NULL,
    provenance          TEXT         NULL,
    observed_at         DATETIME     NOT NULL,
    effective_at        DATETIME     NULL,
    valid_from          DATE         NULL,
    valid_until         DATE         NULL,
    verification_status VARCHAR(16)  NOT NULL DEFAULT 'extracted',
    revision            INT          NOT NULL DEFAULT 1,
    is_current          TINYINT(1)   NOT NULL DEFAULT 1,
    conflict            TINYINT(1)   NOT NULL DEFAULT 0,
    updated_at          DATETIME     NOT NULL,
    UNIQUE KEY ux_fact_id (fact_id),
    UNIQUE KEY ux_fact_key (catalog_id, fact_type, natural_key),
    KEY ix_fact_type (catalog_id, fact_type, is_current),
    KEY ix_fact_upd (catalog_id, updated_at),
    CONSTRAINT fk_fact_catalog FOREIGN KEY (catalog_id) REFERENCES catalogs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS catalog_fact_revisions (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    fact_pk       BIGINT UNSIGNED NOT NULL,
    revision      INT          NOT NULL,
    content_hash  CHAR(64)     NOT NULL,
    normalized    MEDIUMTEXT   NOT NULL,
    source_id     VARCHAR(40)  NOT NULL DEFAULT '',
    kind          VARCHAR(12)  NOT NULL DEFAULT 'revision',
    observed_at   DATETIME     NOT NULL,
    KEY ix_rev_fact (fact_pk, revision),
    CONSTRAINT fk_rev_fact FOREIGN KEY (fact_pk) REFERENCES catalog_facts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
