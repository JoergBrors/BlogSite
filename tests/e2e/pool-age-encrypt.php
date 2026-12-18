<?php
// Hilfsskript für pool-age-interop.mjs: schreibt das age-Chiffrat von <size> Bytes <byte> an <recipient> auf stdout.
require __DIR__ . '/../../vendor/autoload.php';
[, $rcp, $size, $byte] = $argv;
fwrite(STDOUT, BlogSite\Pool\Age::encrypt(str_repeat(chr((int) $byte), (int) $size), [$rcp]));
