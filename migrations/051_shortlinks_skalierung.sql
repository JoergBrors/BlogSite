-- Kurz-URLs für ~2 Mio. Einträge (ADR-PUBLIC-006): schnelle Suche und Blättern ohne OFFSET.
-- Code: ASCII, binärer Vergleich (kleinerer Index, Treffer exakt, Präfix-Suche über den Primärschlüssel).
ALTER TABLE short_links MODIFY code VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL;
-- Blättern: neueste zuerst, stabil über (created_at, code)
ALTER TABLE short_links ADD KEY ix_sl_list (key_id, created_at, code);
-- Ziel-Suche nach Anfang der Adresse (https://host/pfad…)
ALTER TABLE short_links ADD KEY ix_sl_target (target(191));
-- Der alte Index ist im neuen enthalten
ALTER TABLE short_links DROP KEY ix_sl_created;
-- Textsuche in der Ziel-Adresse (Wörter, MariaDB InnoDB)
ALTER TABLE short_links ADD FULLTEXT KEY ft_sl_target (target);
