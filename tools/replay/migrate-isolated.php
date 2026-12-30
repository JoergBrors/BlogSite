<?php
putenv('DB_NAME=test_replay');
require dirname(__DIR__, 2).'/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2).'/config');
$p = BlogSite\Db::pdo();
echo 'db=', $p->query('SELECT DATABASE()')->fetchColumn(), "\n";
$n = BlogSite\Setup\Migrator::runIfPending($p, dirname(__DIR__, 2).'/migrations');
echo 'applied ', count($n), "\n";
echo 'tables ', $p->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn(), "\n";
