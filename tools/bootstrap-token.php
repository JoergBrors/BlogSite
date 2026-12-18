<?php
declare(strict_types=1);
// Erzeugt den einmaligen Bootstrap-Token (gültig 60 Minuten). Der Klartext wird nur hier ausgegeben, serverseitig bleibt der Hash.
require __DIR__ . '/../vendor/autoload.php';
$file = __DIR__ . '/../config/bootstrap.json';
$token = (new BlogSite\Setup\BootstrapToken($file))->issue(3600);
echo "Bootstrap-Token (einmalig, 60 Minuten gültig):\n$token\n";
