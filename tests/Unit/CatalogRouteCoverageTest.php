<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Jede POST-Aktion der Catalog-Templates muss in ProtectedRoutes geroutet sein (sonst HTTP 405). */
final class CatalogRouteCoverageTest extends TestCase
{
    public function testEveryCatalogFormActionIsRouted(): void
    {
        $root = dirname(__DIR__, 2);
        preg_match('#admin/catalogs/\(([^)]+)\)\$#', (string) file_get_contents($root . '/src/ProtectedRoutes.php'), $m);
        $routed = explode('|', $m[1]);
        $used = [];
        foreach (array_merge(glob($root . '/templates/*catalog*.php') ?: [], [$root . '/templates/anreicherung.php']) as $f) {
            preg_match_all('#action="/admin/catalogs/([a-z0-9-]+)"#', (string) file_get_contents($f), $mm);
            $used = array_merge($used, $mm[1]);
            preg_match_all("#\\\$act\\('(anr-[a-z]+)'#", (string) file_get_contents($f), $m2);
            $used = array_merge($used, $m2[1]);
        }
        $used = array_unique($used);
        $this->assertContains('v2-kopie', $used);
        $this->assertContains('profil-speichern', $used);
        $this->assertContains('anr-hoch', $used);
        $this->assertSame([], array_values(array_diff($used, $routed, ['export'])), 'Nicht geroutete Aktionen');
        foreach ($used as $verb) { // zweite Freigabeliste: sonst antwortet App::handle() vor dem Routing mit 405
            $this->assertTrue(\BlogSite\ProtectedRoutes::allowsPost('/admin/catalogs/' . $verb), $verb . ' fehlt in allowsPost()');
        }
    }
}
