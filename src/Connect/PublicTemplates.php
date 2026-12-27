<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use BlogSite\Catalog\CatalogImport;
use BlogSite\Catalog\CatalogSchema;
use PDO;

/**
 * Öffentliche Vorlagen ohne Anmeldung (ADR-RESEARCH-008): Downloads leerer/mitgelieferter/ausdrücklich freigegebener Vorlagen
 * und Einreichung mit Zeit-Token, Honeypot und Rate-Limit. Nichts wird dabei aktiviert oder veröffentlicht.
 */
final class PublicTemplates
{
    public const MAX_BYTES = 300000;
    private const MIN_AGE = 3;
    private const MAX_AGE = 7200;

    public function __construct(private readonly string $root, private readonly string $secret)
    {
    }

    /** Signiertes Formular-Token „zeit.signatur“: belegt, dass das Formular einige Sekunden offen war. */
    public function token(?int $now = null): string
    {
        $t = (string) ($now ?? time());
        return $t . '.' . substr(hash_hmac('sha256', 'vorlagen|' . $t, $this->secret), 0, 32);
    }

    public function tokenOk(string $token, ?int $now = null): bool
    {
        if (preg_match('/^(\d{9,11})\.([0-9a-f]{32})$/', $token, $m) !== 1) {
            return false;
        }
        if (!hash_equals(substr(hash_hmac('sha256', 'vorlagen|' . $m[1], $this->secret), 0, 32), $m[2])) {
            return false;
        }
        $age = ($now ?? time()) - (int) $m[1];
        return $age >= self::MIN_AGE && $age <= self::MAX_AGE;
    }

    /** @return list<array{id:string,name:string,description:string,sources:int}> mitgelieferte Catalog-Vorlagen */
    public function bundled(): array
    {
        $out = [];
        foreach (glob($this->root . '/catalogs/templates/*.catalog.json') ?: [] as $f) {
            $j = json_decode((string) file_get_contents($f), true);
            if (is_array($j) && isset($j['id'], $j['name'])) {
                $out[] = ['id' => (string) $j['id'], 'name' => (string) $j['name'], 'description' => (string) ($j['description'] ?? ''), 'sources' => count((array) ($j['sources'] ?? []))];
            }
        }
        usort($out, static fn($a, $b) => strcmp($a['id'], $b['id']));
        return $out;
    }

    public function bundledJson(string $id): ?string
    {
        if (preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $id) !== 1) {
            return null;
        }
        $f = $this->root . '/catalogs/templates/' . $id . '.catalog.json';
        return is_file($f) ? (string) file_get_contents($f) : null;
    }

    /**
     * Strenge Prüfung einer eingereichten Datei.
     * @return array{0:string,1:array<string,mixed>} Art (component|catalog) und geprüfte Daten
     * @throws \InvalidArgumentException
     */
    public static function validate(string $raw): array
    {
        if ($raw === '' || strlen($raw) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Datei leer oder größer als 300 KB.');
        }
        $j = json_decode($raw, true, 32);
        if (!is_array($j)) {
            throw new \InvalidArgumentException('Das ist kein gültiges JSON.');
        }
        if (($j['kind'] ?? '') === ComponentTemplate::KIND) {
            return ['component', ComponentTemplate::parse($raw)];
        }
        $list = CatalogImport::parse($raw, 'json');
        if (count($list) !== 1) {
            throw new \InvalidArgumentException('Bitte genau einen Catalog (oder eine Recherche-Vorlage) einreichen.');
        }
        return ['catalog', CatalogSchema::validate($list[0])];
    }

    /** Einreichen: Honeypot und Token zuerst, dann Prüfung, dann Ablage zur Administrator-Prüfung. @throws \InvalidArgumentException */
    public function submit(TemplateSubmissions $subs, string $raw, string $token, string $honeypot, string $visitor): int
    {
        if ($honeypot !== '' || !$this->tokenOk($token)) {
            throw new \InvalidArgumentException('Das Formular war zu kurz oder zu lange offen. Bitte Seite neu laden und erneut senden.');
        }
        [$kind, $data] = self::validate($raw);
        return $subs->submitAnonymous($kind, $data, $visitor);
    }
}
