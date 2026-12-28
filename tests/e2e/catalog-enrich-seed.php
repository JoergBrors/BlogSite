<?php
// Legt für den Browser-Test einen synthetischen V1-Catalog an (tst-e2e-v1) bzw. räumt alle tst-e2e-* wieder auf. Aufruf: catalog-enrich-seed.php seed|clean
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$p = BlogSite\Db::pdo();
$repo = new BlogSite\Catalog\CatalogRepository($p, fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));
if (($argv[1] ?? '') === 'seed') {
    $repo->save(['id' => 'tst-e2e-v1', 'name' => 'E2E V1', 'visibility' => 'public', 'retention_days' => 30, 'sources' => [['id' => 'feed-a', 'name' => 'Feed A', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'trust' => 'official']], 'processing' => [['type' => 'normalize']]], 'test-e2e');
    echo "seeded\n";
    return;
}
$n = 0;
foreach ($p->query("SELECT catalog_key FROM catalogs WHERE catalog_key LIKE 'tst-e2e-%'")->fetchAll(PDO::FETCH_COLUMN) as $k) { $repo->delete((string) $k); $n++; }
echo "cleaned $n\n";
