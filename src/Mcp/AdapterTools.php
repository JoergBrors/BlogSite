<?php
declare(strict_types=1);

namespace BlogSite\Mcp;

use BlogSite\Connect\AdapterCatalog;

/**
 * Lesende Adapter-Werkzeuge (ADR-PLATFORM-013, Scope catalog:review): nur Selbstauskunft der Runtimes, keine Ausführung, kein Abruf, keine Änderung.
 * Ausführende Werkzeuge (adapter_test …) folgen getrennt mit eigenem Scope; über Public MCP ist nichts davon erreichbar.
 */
final class AdapterTools
{
    public const TOOLS = ['adapter_list', 'adapter_get', 'adapter_health', 'adapter_runtime_info'];

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly \PDO $pdo, private readonly \Closure $now)
    {
    }

    /** @param array<string,mixed> $a @return array<string,mixed> */
    public function run(string $tool, array $a): array
    {
        $c = new AdapterCatalog($this->pdo, $this->now);
        $f = [];
        if (isset($a['runtime'])) {
            $f['runtime'] = (int) $a['runtime'];
        }
        return match ($tool) {
            'adapter_list' => $c->list($f + (isset($a['type']) ? ['type' => (string) $a['type']] : []) + (isset($a['supported']) ? ['supported' => (bool) $a['supported']] : [])),
            'adapter_get' => $c->get((string) ($a['adapterId'] ?? ''), $f['runtime'] ?? null),
            'adapter_health' => $c->health($f),
            'adapter_runtime_info' => $c->runtimeInfo($f),
            default => throw new \InvalidArgumentException('Werkzeug unbekannt.'),
        };
    }
}
