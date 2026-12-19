-- §7 Author App über Connect: Eigentümer (menschliche Identität) und erlaubte Browser-Origin einer Verbindung. Nur additiv, harmlos.
ALTER TABLE connect_connections ADD COLUMN IF NOT EXISTS owner_oid VARCHAR(64) NULL;
ALTER TABLE connect_connections ADD COLUMN IF NOT EXISTS allowed_origin VARCHAR(200) NULL;
