<?php
declare(strict_types=1);
// Dev-Seed mit ausschließlich synthetischen Testdaten (is_test_data = 1). Nie gegen Produktion ausführen.
require __DIR__ . '/../vendor/autoload.php';

use BlogSite\{Db, Env, Markdown};

Env::load(__DIR__ . '/../config');
$pdo = Db::pdo();

$long = "## Ausgangslage\n\nDieser Testartikel ist absichtlich lang, damit Scrollverhalten, Lesebreite und unabhängige Scrollbereiche geprüft werden können.\n\n";
for ($i = 1; $i <= 14; $i++) {
    $long .= "## Abschnitt $i\n\nLorem-ipsum-freier Testtext: Ein Backup ist erst dann ein Backup, wenn die Wiederherstellung regelmäßig geübt wurde. Dieser Absatz wiederholt sich zu Testzwecken und enthält einen [Link](https://example.org/test-$i). Lange Wörter wie Wiederherstellungszeitpunktzielvorgabe prüfen den Umbruch auf schmalen Bildschirmen.\n\n";
    if ($i === 3) {
        $long .= "```powershell\nGet-ChildItem -Path C:\\Backup -Recurse |\n  Where-Object { \$_.LastWriteTime -lt (Get-Date).AddDays(-30) } |\n  Measure-Object -Property Length -Sum\n```\n\n";
    }
    if ($i === 5) {
        $long .= "| Kennzahl | Ziel | Messung | Verantwortlich | Kommentar zur Auswertung im Quartal |\n|---|---|---|---|---|\n| RPO | 4 Stunden | Stündlich | Betrieb | Dieser Wert ist synthetisch und dient nur dem Test breiter Tabellen. |\n| RTO | 8 Stunden | Quartalsweise | Betrieb | Ebenfalls synthetisch. |\n\n";
    }
}

$articles = [
    ['blog', 'restore-test-in-der-praxis', 'Restore-Test in der Praxis', 'Warum Wiederherstellung geübt werden muss und wie ein kleiner Testplan aussieht.', 'Betrieb', ['Backup', 'Betrieb'], $long, null, 0, []],
    ['blog', 'markdown-sicher-ausliefern', 'Markdown sicher ausliefern', 'Roh-HTML entfernen, Links prüfen, Ausgabe escapen: ein kurzer Leitfaden.', 'Webentwicklung', ['Sicherheit', 'Webentwicklung'], "Markdown ist portabel, aber nie blind zu vertrauen.\n\n- Roh-HTML entfernen\n- Unsichere Link-Schemata verwerfen\n- Ausgabe kontextgerecht escapen\n\n> Testdaten: nicht veröffentlicht.\n", null, 0, []],
    ['blog', 'automatisierung-mit-powershell', 'Automatisierung mit PowerShell', 'Kleine Skripte, klare Verantwortlichkeiten, nachvollziehbare Läufe.', 'Automatisierung', ['PowerShell', 'Automatisierung'], "## Idee\n\nWiederkehrende Aufgaben gehören in Skripte mit Protokoll.\n\n```powershell\nWrite-Host 'Hallo Welt'\n```\n", null, 0, []],
    ['blog', 'azure-betrieb-im-alltag', 'Azure-Betrieb im Alltag', 'Was im laufenden Betrieb wirklich zählt: Monitoring, Kosten, Zuständigkeiten.', 'Cloud', ['Azure', 'Betrieb'], "Ein Überblick über typische Betriebsaufgaben.\n\n1. Monitoring\n2. Kosten\n3. Zuständigkeiten\n", null, 0, []],
    ['research', 'powershell-radar', 'PowerShell-Radar', 'Laufender Überblick über Neuerungen, mit Quellen und Prüfdatum.', 'Automatisierung', ['PowerShell', 'Automatisierung'], "Dieser Testeintrag zeigt eine KI-unterstützte Recherche. Ankündigungen, Vorschauen und stabile Releases werden getrennt.\n\n## Einordnung\n\nSynthetische Aussage zu Testzwecken; keine reale Quelle bewertet.\n", '2026-12-01', 1, [['Beispielquelle 1 (synthetisch)', 'https://example.org/quelle-1'], ['Beispielquelle 2 (synthetisch)', 'https://example.org/quelle-2']]],
    ['research', 'm365-backup-radar', 'Microsoft-365-Backup-Radar', 'Was ist neu bei Backup und Wiederherstellung in Microsoft 365?', 'Cloud', ['Backup', 'Azure'], "Testeintrag einer Recherche. Der Inhalt ist erfunden und dient der Oberflächenprüfung.\n", '2026-11-20', 1, [['Beispielquelle (synthetisch)', 'https://example.org/m365']]],
    ['blog', 'azure-operations-day-to-day', 'Azure operations, day to day', 'What really matters in running operations: monitoring, cost, ownership.', 'Cloud', ['Azure', 'Operations'], "An overview of typical operations tasks.\n\n1. Monitoring\n2. Cost control\n3. Ownership", null, 0, [], 'en', 'azure-ops'],
    ['research', 'english-only-radar', 'English-only radar', 'Synthetic test entry that exists in English only.', 'Cloud', ['Azure'], "This test entry has no German version and shows the language fallback.", '2026-12-01', 1, [], 'en', null],
];

$pdo->beginTransaction();
$pdo->exec("DELETE FROM articles WHERE is_test_data = 1");
$ins = $pdo->prepare("INSERT INTO articles (slug,lang,translation_group,kind,title,summary,category,body_md,body_html,body_text,ai_assisted,checked_at,published_at,status,is_test_data)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?, 'published', 1)");
$topic = $pdo->prepare('INSERT INTO topics (name) VALUES (?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)');
$link = $pdo->prepare('INSERT IGNORE INTO article_topics (article_id, topic_id) VALUES (?,?)');
$src = $pdo->prepare('INSERT INTO article_sources (article_id, position, title, url) VALUES (?,?,?,?)');
$day = 0;
foreach ($articles as $a) {
    [$kind, $slug, $title, $summary, $cat, $tops, $md, $checked, $ai, $sources] = $a;
    $lang = $a[10] ?? 'de';
    $group = array_key_exists(11, $a) ? $a[11] : ($slug === 'azure-betrieb-im-alltag' ? 'azure-ops' : null);
    $html = Markdown::toHtml($md);
    $published = gmdate('Y-m-d H:i:s', strtotime('2026-12-10 08:00:00 UTC') - 86400 * $day++);
    $ins->execute([$slug, $lang, $group, $kind, $title, $summary, $cat, $md, $html, Markdown::toText($html), $ai, $checked, $published]);
    $id = (int) $pdo->lastInsertId();
    foreach ($tops as $t) {
        $topic->execute([$t]);
        $link->execute([$id, (int) $pdo->lastInsertId()]);
    }
    foreach ($sources as $i => [$st, $su]) {
        $src->execute([$id, $i, $st, $su]);
    }
}
$pdo->commit();
echo count($articles) . " Testartikel angelegt\n";
