-- Öffentliches Runtime-Zertifikat (DER, Base64) zum Download; nie ein privater Schlüssel. Additiv.
ALTER TABLE azure_identities ADD COLUMN cert_der TEXT NULL AFTER cert_not_after;
