<?php
// Hilfswerkzeug für article-content.mjs: legt synthetische Artikel an (slug tst-e2e-acs-*) bzw. entfernt sie; archive/publish schaltet den Status.
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
\BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = \BlogSite\Db::pdo();
$cmd = $argv[1] ?? '';
if ($cmd === 'clean' || $cmd === 'seed') {
    $pdo->exec("DELETE FROM articles WHERE slug LIKE 'tst-e2e-acs-%'");
}
if ($cmd === 'seed') {
    $md = "Vorspann 🚀 e\u{0301}\r\n\r\n# Titel\r\n\r\n## Einleitung\r\n" . str_repeat('Größe ☃ 日本語 🚀. ', 400) . "\r\n\r\n## Änderungen seit dem letzten Stand\r\nText mit Umlaut-Kennung.\r\n\r\n## Ende\r\nSchluss";
    $ins = $pdo->prepare("INSERT INTO articles (slug, lang, kind, title, summary, category, body_md, body_html, body_text, ai_assisted, checked_at, published_at, status, is_test_data, owner_oid) VALUES (?,?,?,?,?,'',?,?,?,0,NULL,UTC_TIMESTAMP(),?,0,'tst-e2e')");
    $ins->execute(['tst-e2e-acs-pub', 'de', 'blog', 'E2E Inhaltsabruf', 'Kurz', $md, '<p>Inhalt 🚀</p>', 'Inhalt', 'published']);
    $ins->execute(['tst-e2e-acs-draft', 'de', 'blog', 'Entwurf', '', 'geheim', '<p>geheim</p>', 'geheim', 'draft']);
    echo hash('sha256', $md);
}
if ($cmd === 'archive') {
    $pdo->exec("UPDATE articles SET status = 'archived' WHERE slug = 'tst-e2e-acs-pub'");
}
if ($cmd === 'edit') {
    $pdo->exec("UPDATE articles SET body_md = CONCAT(body_md, ' geaendert') WHERE slug = 'tst-e2e-acs-pub'");
}
