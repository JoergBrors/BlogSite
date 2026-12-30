<?php
putenv('DB_NAME=test_replay');
require dirname(__DIR__, 2).'/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2).'/config');
$p = BlogSite\Db::pdo();
if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'test_replay') { exit("falsche DB\n"); }
$d = json_decode(file_get_contents(dirname(__DIR__, 2).'/tests/BlogSite_Produktiv_Catalog_Snapshot_2026-12-30.json'), true);
$repo = new BlogSite\Catalog\CatalogRepository($p, fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));
foreach ($d['catalogs'] as $c) {
    try {
        $r = $repo->save($c['definition'], 'replay-test');
        $repo->setEnabled($c['key'], true);
        echo $c['key'], ' ok ', json_encode($r), "\n";
    } catch (Throwable $e) { echo $c['key'], ' FEHLER ', get_class($e), ': ', substr($e->getMessage(), 0, 300), "\n"; }
}
foreach ($repo->all() as $c) echo $c['catalog_key'], ' v', $c['current_version'], ' vis=', $c['visibility'], ' tpl=', $c['is_template'], "\n";
$m = new BlogSite\Catalog\EnrichmentMaster($p, fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));
echo 'catalog_list -> ', count($m->catalogList()), " Catalogs\n";
