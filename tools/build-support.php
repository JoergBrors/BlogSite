<?php
declare(strict_types=1);

// Wandelt docs/support/{de,en}/{anleitungen,referenz}/NN-slug.md in HTML-Fragmente unter templates/support/ um (ADR-SUPPORT-001).
// Aufruf: php tools/build-support.php [Zielordner]   (ohne Argument: templates/support; zum Prüfen der Aktualität ein Temp-Ordner)
require dirname(__DIR__) . '/vendor/autoload.php';

use BlogSite\Markdown;

$root = dirname(__DIR__);
$out = $argv[1] ?? $root . '/templates/support';
$groups = ['anleitungen' => 'guides', 'referenz' => 'reference'];
foreach (['de', 'en'] as $lang) {
    @mkdir("$out/$lang", 0775, true);
    foreach (glob("$out/$lang/*") ?: [] as $old) {
        @unlink($old);
    }
    $index = [];
    foreach ($groups as $dir => $group) {
        $files = glob("$root/docs/support/$lang/$dir/*.md") ?: [];
        sort($files);
        foreach ($files as $f) {
            $slug = preg_replace('/^\d+-/', '', basename($f, '.md'));
            if (preg_match(BlogSite\Support::SLUG, (string) $slug) !== 1) {
                fwrite(STDERR, "Ungültiger Slug: $f\n");
                exit(1);
            }
            $md = str_replace("\r\n", "\n", (string) file_get_contents($f));
            if (preg_match('/^# (.+)\n/', $md, $m) !== 1) {
                fwrite(STDERR, "Erste Zeile muss „# Titel“ sein: $f\n");
                exit(1);
            }
            $html = Markdown::toHtml(substr($md, strlen($m[0])));
            file_put_contents("$out/$lang/$slug.html", $html);
            $index[] = ['slug' => $slug, 'group' => $group, 'title' => $m[1], 'text' => Markdown::toText($html)];
        }
    }
    file_put_contents("$out/$lang/_index.php", "<?php\n// Erzeugt von tools/build-support.php – nicht von Hand ändern.\nreturn " . var_export($index, true) . ";\n");
}
echo "Support-Seiten erzeugt in $out\n";
