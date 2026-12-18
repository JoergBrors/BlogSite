<?php
declare(strict_types=1);

namespace BlogSite\Agents;

/**
 * Deklarative, versionierte Agentendefinition (ADR-INFRA-005). Streng validiert: unbekannte Schlüssel werden abgelehnt.
 * Enthält keine Zugangsdaten und keinen Instruktionstext – nur einen neutralen Verweis (instructions_ref) auf die Datei in der externen Runtime.
 */
final class AgentDefinition
{
    public const MAX_BYTES = 8192;
    private const KEYS = ['provider', 'model', 'instructions_ref', 'sources_allowlist', 'mcp_servers', 'tools', 'schedule', 'recipients', 'budget', 'max_attempts', 'concurrency', 'lease_seconds', 'catchup_minutes'];
    private const BUDGET_KEYS = ['max_runtime_seconds', 'max_cost_cents_per_run', 'max_cost_cents_per_day'];

    /** @return array<string,mixed> @throws \InvalidArgumentException */
    public static function validate(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Definition zu groß (max. 8 KB).');
        }
        try {
            $d = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('Definition ist kein gültiges JSON.');
        }
        if (!is_array($d) || array_is_list($d)) {
            throw new \InvalidArgumentException('Definition muss ein Objekt sein.');
        }
        if ($unknown = array_diff(array_keys($d), self::KEYS)) {
            throw new \InvalidArgumentException('Unbekannte Felder: ' . implode(', ', array_map(static fn($k) => substr((string) $k, 0, 30), $unknown)));
        }
        $out = [];
        $out['provider'] = self::str($d, 'provider', '/^[a-z0-9][a-z0-9-]{1,29}$/');
        $out['model'] = self::str($d, 'model', '/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,79}$/');
        $out['instructions_ref'] = self::str($d, 'instructions_ref', '/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,79}$/');
        if (str_contains($out['instructions_ref'], '..') || str_contains($out['instructions_ref'], '//')) {
            throw new \InvalidArgumentException('instructions_ref ungültig.');
        }
        $out['sources_allowlist'] = self::list($d, 'sources_allowlist', 50, static fn($h) => is_string($h) && strlen($h) <= 253 && preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $h) === 1, 'Quellen müssen Hostnamen sein (keine IPs, URLs oder Platzhalter).');
        $out['mcp_servers'] = self::list($d, 'mcp_servers', 20, static fn($n) => is_string($n) && preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $n) === 1, 'MCP-Server nur als freigegebene Namen.');
        $out['tools'] = self::list($d, 'tools', 20, static fn($n) => is_string($n) && preg_match('/^[a-z0-9][a-z0-9._-]{1,39}$/', $n) === 1, 'Werkzeugnamen ungültig.');
        $out['recipients'] = self::list($d, 'recipients', 10, static fn($r) => is_string($r) && preg_match('/^age1[02-9ac-hj-np-z]{58}$/', $r) === 1, 'Empfänger müssen öffentliche age-Schlüssel sein.');
        if ($out['recipients'] === []) {
            throw new \InvalidArgumentException('Mindestens ein öffentlicher age-Empfänger ist nötig – Ergebnisse werden nie unverschlüsselt abgelegt.');
        }
        $out['schedule'] = Schedule::validate($d['schedule'] ?? null);
        $b = $d['budget'] ?? [];
        if (!is_array($b) || ($x = array_diff(array_keys($b), self::BUDGET_KEYS))) {
            throw new \InvalidArgumentException('Budget ungültig.');
        }
        $out['budget'] = [
            'max_runtime_seconds' => self::int($b, 'max_runtime_seconds', 60, 3600, 900),
            'max_cost_cents_per_run' => self::int($b, 'max_cost_cents_per_run', 0, 100000, 0),
            'max_cost_cents_per_day' => self::int($b, 'max_cost_cents_per_day', 0, 1000000, 0),
        ];
        $out['max_attempts'] = self::int($d, 'max_attempts', 1, 10, 3);
        $out['concurrency'] = self::int($d, 'concurrency', 1, 5, 1);
        $out['lease_seconds'] = self::int($d, 'lease_seconds', 30, 900, 120);
        $out['catchup_minutes'] = self::int($d, 'catchup_minutes', 0, 1440, 120);
        return $out;
    }

    /** @param array<string,mixed> $d */
    private static function str(array $d, string $k, string $re): string
    {
        $v = $d[$k] ?? null;
        if (!is_string($v) || preg_match($re, $v) !== 1) {
            throw new \InvalidArgumentException("Feld {$k} fehlt oder ist ungültig.");
        }
        return $v;
    }

    /** @param array<string,mixed> $d @return list<string> */
    private static function list(array $d, string $k, int $max, callable $ok, string $msg): array
    {
        $v = $d[$k] ?? [];
        if (!is_array($v) || !array_is_list($v) || count($v) > $max) {
            throw new \InvalidArgumentException("Feld {$k} ungültig.");
        }
        foreach ($v as $item) {
            if (!$ok($item)) {
                throw new \InvalidArgumentException($msg);
            }
        }
        return array_values(array_unique($v));
    }

    /** @param array<string,mixed> $d */
    private static function int(array $d, string $k, int $min, int $max, int $default): int
    {
        $v = $d[$k] ?? $default;
        if (!is_int($v) || $v < $min || $v > $max) {
            throw new \InvalidArgumentException("Feld {$k} muss zwischen {$min} und {$max} liegen.");
        }
        return $v;
    }
}
