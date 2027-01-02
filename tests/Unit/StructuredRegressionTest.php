<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, CatalogSchema, FactSchemas};
use BlogSite\Knowledge\FactStore;
use BlogSite\Mcp\KnowledgeReadTools;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Regression „Structured Data“: echter GMM-Referenz-Catalog, Positions-/Join-Spalten, Persistenz von 36 + 10 Fakten und tatsächlicher MCP-Abruf ohne Vermischung der Wertungen. Synthetische Catalogs `tst-sdr-*`. */
final class StructuredRegressionTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;

    private function catalog(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/german-moto-masters-600.v2.catalog.json'), true);
    }

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM catalog_facts LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 078/079.');
        }
        $this->t = new \DateTimeImmutable('2027-01-01 10:00:00', new \DateTimeZone('UTC'));
        $this->clean();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key LIKE 'tst-sdr-%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-sdr-%'");
    }

    public function testReferenceCatalogUsesPositionsJoinAndKeepsClassesSeparate(): void
    {
        $v = CatalogSchema::validate($this->catalog());
        $by = array_column($v['factSchemas'], null, 'type');
        foreach (['championship_standing', 'rookie_standing'] as $t) {
            $cols = array_column($by[$t]['extract']['columns'], null, 'name');
            self::assertSame([1, 2, 3, 4, 5, 6], [$cols['rank']['position'], $cols['first_name']['position'], $cols['last_name']['position'], $cols['number']['position'], $cols['bike']['position'], $cols['points']['position']]);
            self::assertSame([2, 3], $cols['rider']['join']);
            self::assertSame(['season', 'class', 'rank'], $by[$t]['naturalKey']);
            self::assertSame('600', $by[$t]['extract']['constants']['class']);
        }
        self::assertNotSame($by['championship_standing']['extract']['urlMatch'], $by['rookie_standing']['extract']['urlMatch']);
        self::assertSame(['championship_standing' => ['min' => 36, 'max' => 36], 'rookie_standing' => ['min' => 10, 'max' => 10]], $v['expectations']['facts'], 'Erwartungen nicht reduziert');
    }

    public function testFactsArePersistedAndReadBackThroughPublicMcpWithoutMixing(): void
    {
        $repo = new CatalogRepository($this->pdo, fn() => $this->t);
        $d = $this->catalog();
        $d['id'] = 'tst-sdr-gmm';
        $d['visibility'] = 'public';
        $d['sources'][1]['enabled'] = true;
        unset($d['expectations']);
        $repo->save($d, 'oid');
        $repo->setEnabled('tst-sdr-gmm', true);
        $cid = (int) $this->pdo->query("SELECT id FROM catalogs WHERE catalog_key = 'tst-sdr-gmm'")->fetchColumn();
        $def = ['factSchemas' => FactSchemas::validate($d['factSchemas'])];
        $rows = [];
        foreach ([['championship_standing', 36], ['rookie_standing', 10]] as [$type, $n]) {
            for ($r = 1; $r <= $n; $r++) {
                $rows[] = ['type' => $type, 'schemaVersion' => 1, 'normalized' => ['season' => 2026, 'class' => '600', 'rank' => $r, 'first_name' => 'V' . $r, 'last_name' => 'N' . $r, 'rider' => 'V' . $r . ' N' . $r, 'number' => 100 + $r, 'bike' => 'Bike', 'points' => 10.5 + $r], 'provenance' => ['url' => 'https://www.german-moto-masters.de/x', 'row' => $r]];
            }
        }
        $res = (new FactStore($this->pdo, fn() => $this->t))->ingest($cid, $def, $rows, ['source' => 'gmm-results']);
        self::assertSame(46, $res['inserted']);
        self::assertSame([], $res['rejected']);
        $tools = new KnowledgeReadTools($this->pdo, fn() => $this->t);
        $champ = $tools->run('catalog_get_facts', ['catalog' => 'tst-sdr-gmm', 'factType' => 'championship_standing', 'limit' => 100, 'maxChars' => 200000]);
        $rook = $tools->run('catalog_get_facts', ['catalog' => 'tst-sdr-gmm', 'factType' => 'rookie_standing', 'limit' => 100, 'maxChars' => 200000]);
        self::assertSame([36, 36, false], [$champ['total'], $champ['returned'], $champ['truncated']]);
        self::assertSame([10, 10, false], [$rook['total'], $rook['returned'], $rook['truncated']]);
        self::assertSame('V1 N1', $champ['items'][0]['values']['rider'], 'vollständige Fahrernamen');
        self::assertSame('2026|600|1', $champ['items'][0]['naturalKey']);
        foreach (array_merge($champ['items'], $rook['items']) as $i) {
            self::assertSame([2026, '600'], [$i['values']['season'], $i['values']['class']]);
        }
        foreach ($rook['items'] as $i) {
            self::assertSame('rookie_standing', $i['factType']);
        }
    }

    public function testMediaExtensionsAndTransformOpsAreIdenticalInAgentAndServer(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/agent/src/catalog/deeplink.mjs');
        self::assertSame(1, preg_match("/MEDIA_EXTENSIONS = \\[([^\\]]+)\\]/", $js, $m));
        self::assertSame(\BlogSite\Catalog\LinkPolicy::MEDIA_EXTENSIONS, array_map(static fn($x) => trim($x, " '"), explode(',', $m[1])));
        $tb = (string) file_get_contents(dirname(__DIR__, 2) . '/agent/src/catalog/adapters/html-table.mjs');
        self::assertSame(1, preg_match("/TRANSFORM_OPS = \\[([^\\]]+)\\]/", $tb, $t));
        self::assertSame(FactSchemas::TRANSFORM_OPS, array_map(static fn($x) => trim($x, " '"), explode(',', $t[1])));
        self::assertSame('media_excluded', \BlogSite\Catalog\LinkPolicy::check(['enabled' => true, 'hosts' => ['h.example']], 'https://h.example/a/bild.JPG'));
        self::assertSame('type_not_allowed', \BlogSite\Catalog\LinkPolicy::check(['enabled' => true, 'hosts' => ['h.example'], 'types' => ['html']], 'https://h.example/a.pdf'));
        self::assertNull(\BlogSite\Catalog\LinkPolicy::check(['enabled' => true, 'hosts' => ['h.example'], 'types' => ['html', 'pdf']], 'https://h.example/a.pdf'));
    }

    public function testClassificationConfigurationIsValidatedStrictly(): void
    {
        $lp = $this->catalog()['linkPolicy'];
        $v = CatalogSchema::linkPolicy($lp);
        self::assertSame(['century' => 2000, 'min' => 20, 'max' => 40], $v['classify']['shortYears']);
        self::assertSame(['season', 'class'], $v['classify']['inherit']);
        self::assertSame('unknown_validity', $v['classify']['requirements']['regulation']['seasonMode']);
        self::assertSame(['docType'], $v['classify']['requirements']['regulation']['require']);
        $with = static fn(array $c) => ['classify' => $c + $lp['classify']] + $lp;
        $bad = [
            'Jahrhundert' => ['shortYears' => ['century' => 1800, 'min' => 20, 'max' => 40]],
            'Spanne zu groß' => ['shortYears' => ['century' => 2000, 'min' => 0, 'max' => 99]],
            'min > max' => ['shortYears' => ['century' => 2000, 'min' => 40, 'max' => 20]],
            'Fremdschlüssel shortYears' => ['shortYears' => ['century' => 2000, 'min' => 20, 'max' => 40, 'x' => 1]],
            'inherit unbekannt' => ['inherit' => ['year']],
            'seasonFrom unbekannt' => ['seasonFrom' => ['cookie']],
            'requirements unbekannter Typ' => ['requirements' => ['minutes' => ['require' => ['docType']]]],
            'Begründung fehlt' => ['requirements' => ['regulation' => ['require' => ['docType'], 'notApplicable' => ['season' => 'kurz']]]],
            'Feld doppelt' => ['requirements' => ['regulation' => ['require' => ['season'], 'notApplicable' => ['season' => 'Gilt nicht je Saison']]]],
            'seasonMode ohne Saison-Begründung' => ['requirements' => ['regulation' => ['seasonMode' => 'not_applicable']]],
            'Pflicht-Saison bei cross_season' => ['requirements' => ['regulation' => ['require' => ['season'], 'seasonMode' => 'cross_season']]],
            'Fremdschlüssel requirements' => ['requirements' => ['regulation' => ['require' => ['docType'], 'mode' => 'x']]],
        ];
        foreach ($bad as $name => $c) {
            try {
                CatalogSchema::linkPolicy($with($c));
                self::fail($name . ' muss abgelehnt werden');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            $noSeason = $lp;
            unset($noSeason['classify']['season']);
            CatalogSchema::linkPolicy($noSeason);
            self::fail('shortYears ohne season muss abgelehnt werden');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('season', $e->getMessage());
        }
        $cross = CatalogSchema::linkPolicy($with(['requirements' => ['regulation' => ['seasonMode' => 'cross_season']]]));
        self::assertSame('Gilt saisonübergreifend bis zur Änderung', $cross['classify']['requirements']['regulation']['notApplicable']['season'], 'jede Nicht-Anwendbarkeit hat eine Begründung');
        self::assertSame(['docType', 'class'], $cross['classify']['requirements']['regulation']['require']);
    }

    public function testPrecedenceConfigurationIsValidatedStrictlyAndKeptAsGiven(): void
    {
        $lp = $this->catalog()['linkPolicy'];
        $v = CatalogSchema::linkPolicy($lp);
        $c = $v['classify'];
        self::assertSame(['url', 'title', 'heading', 'caption', 'parent', 'textPattern', 'text'], $c['seasonFrom'], 'Rangfolge unverändert');
        self::assertSame(['regulation', 'schedule', 'standings', 'results', 'report', 'riders'], $c['docTypePriority']);
        self::assertSame(30, $c['textContext']['window']);
        $with = static fn(array $x) => ['classify' => $x + $lp['classify']] + $lp;
        $grp = CatalogSchema::linkPolicy($with(['seasonFrom' => [['title', 'heading'], 'text']]));
        self::assertSame([['title', 'heading'], 'text'], $grp['classify']['seasonFrom'], 'verschachtelte Liste = gleicher Rang');
        $rule = CatalogSchema::linkPolicy($with(['urlRules' => [['path' => '/reglement/', 'match' => 'exact', 'docType' => 'regulation'], ['path' => '/saison-2027/', 'match' => 'prefix', 'season' => 2027]]]));
        self::assertSame(2027, $rule['classify']['urlRules'][1]['season']);
        $bad = [
            'Quelle doppelt' => ['seasonFrom' => ['url', ['url', 'title']]],
            'Quelle unbekannt' => ['seasonFrom' => ['url', 'cookie']],
            'from mit parent' => ['from' => ['url', 'parent']],
            'leere Gruppe' => ['seasonFrom' => ['url', []]],
            'urlRule ohne Wirkung' => ['urlRules' => [['path' => '/x/']]],
            'urlRule Pfad' => ['urlRules' => [['path' => 'x', 'docType' => 'a']]],
            'urlRule match' => ['urlRules' => [['path' => '/x/', 'match' => 'regex', 'docType' => 'a']]],
            'urlRule Fremdschlüssel' => ['urlRules' => [['path' => '/x/', 'docType' => 'a', 'priority' => 1]]],
            'urlRule Saison' => ['urlRules' => [['path' => '/x/', 'season' => 1500]]],
            'docTypePriority unbekannt' => ['docTypePriority' => ['minutes']],
            'docTypePriority doppelt' => ['docTypePriority' => ['results', 'results']],
            'seasonTextPattern ohne Gruppe' => ['seasonTextPattern' => 'saison 20'],
            'seasonTextPattern ungültig' => ['seasonTextPattern' => '(['],
            'textContext Fenster' => ['textContext' => ['window' => 200, 'historical' => ['archiv']]],
            'textContext leer' => ['textContext' => []],
            'textContext Wort zu kurz' => ['textContext' => ['historical' => ['ab']]],
            'textContext Fremdschlüssel' => ['textContext' => ['historical' => ['archiv'], 'future' => ['x']]],
        ];
        foreach ($bad as $name => $x) {
            try {
                CatalogSchema::linkPolicy($with($x));
                self::fail($name . ' muss abgelehnt werden');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUnsupportedColumnAndTransformConfigurationIsRejected(): void
    {
        $base = $this->catalog()['factSchemas'][0];
        $mut = static function (callable $f) use ($base): array {
            $s = $base;
            $f($s);
            return [$s];
        };
        $bad = [
            'position 0' => $mut(static function (&$s) { $s['extract']['columns'][0]['position'] = 0; }),
            'position+join' => $mut(static function (&$s) { $s['extract']['columns'][0]['join'] = [1, 2]; }),
            'join auf integer' => $mut(static function (&$s) { $s['extract']['columns'][0] = ['name' => 'rank', 'join' => [1, 2]]; }),
            'separator ohne join' => $mut(static function (&$s) { $s['extract']['columns'][0]['separator'] = '-'; }),
            'transform unbekannt' => $mut(static function (&$s) { $s['extract']['columns'][0]['transform'] = ['exec']; }),
            'transform ohne Parameter' => $mut(static function (&$s) { $s['extract']['columns'][0]['transform'] = [['op' => 'replace']]; }),
            'transform Muster ungültig' => $mut(static function (&$s) { $s['extract']['columns'][0]['transform'] = [['op' => 'extract', 'pattern' => '(']]; }),
            'transform Fremdschlüssel' => $mut(static function (&$s) { $s['extract']['columns'][0]['transform'] = [['op' => 'strip_prefix', 'value' => '#', 'x' => 1]]; }),
            'select leer' => $mut(static function (&$s) { $s['extract']['select']['headerHasAny'] = []; }),
        ];
        foreach ($bad as $name => $schemas) {
            try {
                FactSchemas::validate($schemas);
                self::fail($name . ' muss abgelehnt werden');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
