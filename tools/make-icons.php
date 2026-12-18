<?php
declare(strict_types=1);
// Erzeugt die PNG-Icons des BDS aus eigener Geometrie (Buch-Symbol). Dev-Werkzeug, benötigt ext-gd.
foreach ([180, 192, 512] as $size) {
    $s = 4; // Supersampling
    $n = $size * $s;
    $im = imagecreatetruecolor($n, $n);
    imagealphablending($im, true);
    $blue = imagecolorallocate($im, 0x1a, 0x4f, 0xc4);
    $white = imagecolorallocate($im, 255, 255, 255);
    imagefill($im, 0, 0, $blue);
    imagesetthickness($im, (int) round($n * 0.055));
    $x0 = (int) ($n * 0.27); $x1 = (int) ($n * 0.5); $x2 = (int) ($n * 0.73);
    $y0 = (int) ($n * 0.3); $y1 = (int) ($n * 0.72);
    foreach ([[$x0, $x1], [$x1, $x2]] as [$a, $b]) {
        imageline($im, $a, $y0, $b, $y0, $white);
        imageline($im, $a, $y0, $a, $y1, $white);
        imageline($im, $b, $y0, $b, $y1, $white);
        imageline($im, $a, $y1, $b, $y1, $white);
    }
    $out = imagecreatetruecolor($size, $size);
    imagecopyresampled($out, $im, 0, 0, 0, 0, $size, $size, $n, $n);
    imagepng($out, __DIR__ . "/../public/assets/icons/icon-$size.png");
    echo "icon-$size.png\n";
}
