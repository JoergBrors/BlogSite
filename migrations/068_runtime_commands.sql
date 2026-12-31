-- Der Agent meldet die Befehlsarten, die er ausführt (Fähigkeiten statt Versionsnummer). Additiv und idempotent.
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS commands_supported VARCHAR(400) NULL;
