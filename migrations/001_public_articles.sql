-- P1: minimales öffentliches Artikelmodell (wird in P2 um Versionen, Reviews und Rollen erweitert).
CREATE TABLE IF NOT EXISTS articles (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  slug         VARCHAR(120) NOT NULL,
  kind         ENUM('blog','research') NOT NULL,
  title        VARCHAR(200) NOT NULL,
  summary      VARCHAR(500) NOT NULL DEFAULT '',
  category     VARCHAR(80)  NOT NULL DEFAULT '',
  body_md      MEDIUMTEXT   NOT NULL,
  body_html    MEDIUMTEXT   NOT NULL,   -- sicher gerenderte öffentliche Fassung
  body_text    MEDIUMTEXT   NOT NULL,   -- Klartext der öffentlichen Fassung für die Suche
  ai_assisted  TINYINT(1)   NOT NULL DEFAULT 0,
  checked_at   DATE NULL,
  published_at DATETIME NULL,           -- UTC
  status       ENUM('draft','in_review','approved','published','archived') NOT NULL DEFAULT 'draft',
  is_test_data TINYINT(1)   NOT NULL DEFAULT 0,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_articles_slug (slug),
  KEY ix_articles_list (status, kind, published_at),
  FULLTEXT KEY ft_articles (title, summary, body_text)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS topics (
  id   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  UNIQUE KEY uq_topics_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS article_topics (
  article_id INT UNSIGNED NOT NULL,
  topic_id   INT UNSIGNED NOT NULL,
  PRIMARY KEY (article_id, topic_id),
  CONSTRAINT fk_at_article FOREIGN KEY (article_id) REFERENCES articles(id) ON DELETE CASCADE,
  CONSTRAINT fk_at_topic   FOREIGN KEY (topic_id)   REFERENCES topics(id)   ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS article_sources (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  article_id INT UNSIGNED NOT NULL,
  position   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  title      VARCHAR(200) NOT NULL,
  url        VARCHAR(500) NOT NULL,
  CONSTRAINT fk_as_article FOREIGN KEY (article_id) REFERENCES articles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
