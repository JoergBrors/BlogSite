<?php
// Legt einen synthetischen Eintrag in known_users an (nur Dev). Aufruf: seed-user.php <oid> <Rollen,kommagetrennt>
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
(new BlogSite\Auth\UserDirectory(BlogSite\Db::pdo(), fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'))))
    ->touch(new BlogSite\Auth\Identity('t', $argv[1], 'Synthetisch', array_filter(explode(',', $argv[2]))));
