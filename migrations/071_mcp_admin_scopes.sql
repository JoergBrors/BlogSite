-- Granulare administrative OAuth-Scopes (ADR-CONNECT-022): Freigabe je OAuth-Client (Komma-Liste) und Bindung von Regelvorschlägen an die Catalog-Revision. Additiv und idempotent.
ALTER TABLE mcp_clients ADD COLUMN IF NOT EXISTS admin_scopes VARCHAR(120) NULL;
ALTER TABLE eng_drafts ADD COLUMN IF NOT EXISTS base_version INT NULL;
ALTER TABLE eng_drafts ADD COLUMN IF NOT EXISTS proposal TEXT NULL;
