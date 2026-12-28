-- Outside (ADR-PUBLIC-001): dritter Veröffentlichungsbereich. Additiv: bestehende Werte und Zeilen bleiben unverändert.
ALTER TABLE articles MODIFY COLUMN kind ENUM('blog','research','outside') NOT NULL;
