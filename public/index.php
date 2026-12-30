<?php
declare(strict_types=1);

header_remove('X-Powered-By'); // PHP-Version nicht preisgeben (expose_php lässt sich auf dem Shared Hosting nicht setzen)
require __DIR__ . '/../vendor/autoload.php';

BlogSite\App::run();
