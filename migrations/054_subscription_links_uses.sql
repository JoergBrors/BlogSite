-- Nachtrag zu 053: Zähler der Nutzungen des Mail-Links (zweimal nutzbar). Für Datenbanken, in denen 053 schon ohne die Spalte lief.
ALTER TABLE subscription_links_used ADD COLUMN IF NOT EXISTS uses TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER link_sha;
