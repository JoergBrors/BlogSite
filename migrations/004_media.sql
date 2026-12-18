-- Öffentliche Medien freigegebener Artikel. Bilder liegen in der Datenbank (kein beschreibbares Webroot) und werden
-- ausschließlich über /media/<sha256>.<ext> ausgeliefert, solange der Artikel veröffentlicht und das Bild Teil der aktuellen Fassung ist.
CREATE TABLE IF NOT EXISTS media (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  article_id INT UNSIGNED NOT NULL,
  sha256     CHAR(64) NOT NULL,
  ext        ENUM('jpg','png','webp') NOT NULL,
  mime       VARCHAR(30) NOT NULL,
  width      SMALLINT UNSIGNED NOT NULL,
  height     SMALLINT UNSIGNED NOT NULL,
  size_bytes INT UNSIGNED NOT NULL,
  data       MEDIUMBLOB NOT NULL,
  alt        VARCHAR(200) NOT NULL,
  caption    VARCHAR(300) NOT NULL DEFAULT '',
  creator    VARCHAR(120) NOT NULL,
  license    VARCHAR(120) NOT NULL,
  source     VARCHAR(300) NOT NULL DEFAULT '',
  is_current TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_media_article_sha (article_id, sha256),
  KEY ix_media_sha (sha256),
  CONSTRAINT fk_media_article FOREIGN KEY (article_id) REFERENCES articles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
