<?php
declare(strict_types=1);

namespace BlogSite\Azure;

use PDO;

/**
 * Azure-Verbindungen, Runtime-Identitäten, Verarbeitungsgruppen und Queues (ADR-INFRA-008/009).
 * Gespeichert werden nur Bezeichner (Tenant, Konto, Client-ID, Queue-Namen) und Zertifikat-Fingerabdrücke – nie Schlüssel oder Tokens.
 */
final class AzureConnections
{
    private const GUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private function ts(): string
    {
        return ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @throws \InvalidArgumentException */
    public function save(string $name, string $tenant, string $sub, string $rg, string $account, string $senderClient): int
    {
        $tenant = strtolower(trim($tenant));
        $sub = strtolower(trim($sub));
        $senderClient = strtolower(trim($senderClient));
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $name) !== 1 || preg_match(self::GUID, $tenant) !== 1 || preg_match('/^[a-z0-9]{3,24}$/', $account) !== 1) {
            throw new \InvalidArgumentException('Name (a–z, 0–9, -), Mandanten-ID (GUID) und Speicherkonto (3–24 Kleinbuchstaben/Ziffern) prüfen.');
        }
        if (($sub !== '' && preg_match(self::GUID, $sub) !== 1) || ($senderClient !== '' && preg_match(self::GUID, $senderClient) !== 1) || ($rg !== '' && preg_match('/^[A-Za-z0-9._()-]{1,90}$/', $rg) !== 1)) {
            throw new \InvalidArgumentException('Abonnement-ID und Client-ID müssen GUIDs sein; Ressourcengruppe nur Buchstaben, Ziffern und ._()-.');
        }
        $this->pdo->prepare('INSERT INTO azure_connections (name, tenant_id, subscription_id, resource_group, storage_account, sender_client_id, created_at) VALUES (?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE tenant_id = VALUES(tenant_id), subscription_id = VALUES(subscription_id), resource_group = VALUES(resource_group), storage_account = VALUES(storage_account), sender_client_id = VALUES(sender_client_id)')
            ->execute([$name, $tenant, $sub !== '' ? $sub : null, $rg !== '' ? $rg : null, $account, $senderClient !== '' ? $senderClient : null, $this->ts()]);
        $st = $this->pdo->prepare('SELECT id FROM azure_connections WHERE name = ?');
        $st->execute([$name]);
        return (int) $st->fetchColumn();
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        return $this->pdo->query('SELECT * FROM azure_connections ORDER BY name')->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function get(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM azure_connections WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** Speichert das Ergebnis eines Verbindungstests (nur Schrittnamen, Status und feste Texte). @param list<array<string,mixed>> $steps */
    public function recordTest(int $id, array $steps): void
    {
        $json = json_encode(array_map(static fn($s) => ['key' => $s['key'], 'label' => $s['label'], 'ok' => $s['ok'], 'detail' => mb_substr((string) $s['detail'], 0, 160)], $steps), JSON_UNESCAPED_UNICODE) ?: '[]';
        $this->pdo->prepare('UPDATE azure_connections SET last_test_at = ?, last_test_json = ? WHERE id = ?')->execute([$this->ts(), mb_strlen($json) <= 2048 ? $json : mb_substr($json, 0, 2048), $id]);
    }

    /** Gruppen je Runtime (connection_id → Gruppennamen). @return array<int,list<string>> */
    public function membership(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT r.connection_id, g.name FROM group_runtimes r JOIN processing_groups g ON g.id = r.group_id ORDER BY g.name')->fetchAll() as $r) {
            $out[(int) $r['connection_id']][] = (string) $r['name'];
        }
        return $out;
    }

    /** Löscht eine Verarbeitungsgruppe samt Queue-Eintrag, Mitgliedschaften und zugehörigen Aufträgen (Kaskade); in Azure bleibt alles. */
    public function deleteGroup(int $id): void
    {
        $this->pdo->prepare('DELETE FROM processing_groups WHERE id = ?')->execute([$id]);
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM azure_connections WHERE id = ?')->execute([$id]);
    }

    /** Legt die Identität einer Runtime an bzw. aktualisiert die Client-ID (Runtime = eigener Service Principal). */
    public function planIdentity(int $azureId, int $conn, string $clientId): void
    {
        $clientId = strtolower(trim($clientId));
        if ($clientId !== '' && preg_match(self::GUID, $clientId) !== 1) {
            throw new \InvalidArgumentException('Client-ID muss eine GUID sein.');
        }
        $this->pdo->prepare("INSERT INTO azure_identities (azure_id, connection_id, client_id, created_at) VALUES (?,?,?,?)
            ON DUPLICATE KEY UPDATE client_id = VALUES(client_id), status = IF(status = 'revoked', 'planned', status)")->execute([$azureId, $conn, $clientId !== '' ? $clientId : null, $this->ts()]);
    }

    public function revokeIdentity(int $azureId, int $conn): void
    {
        $this->pdo->prepare("UPDATE azure_identities SET status = 'revoked' WHERE azure_id = ? AND connection_id = ?")->execute([$azureId, $conn]);
    }

    /** Die Runtime meldet nur öffentliche Zertifikatsdaten (Fingerabdruck, Ablauf) – nie den Schlüssel. */
    public function reportCertificate(int $conn, string $thumbprint, string $notAfter, ?string $certB64 = null): int
    {
        if (preg_match('/^[0-9a-f]{64}$/', $thumbprint) !== 1 || strtotime($notAfter) === false) {
            throw new \InvalidArgumentException('Zertifikatsmeldung ungültig.');
        }
        $der = null;
        if ($certB64 !== null) { // nur ein passendes öffentliches Zertifikat annehmen
            $raw = base64_decode($certB64, true);
            if ($raw === false || strlen($raw) > 1500 || hash('sha256', $raw) !== $thumbprint) {
                throw new \InvalidArgumentException('Zertifikat passt nicht zum Fingerabdruck.');
            }
            $der = $certB64;
        }
        $st = $this->pdo->prepare("UPDATE azure_identities SET cert_der = ?, cert_thumbprint = ?, cert_not_after = ?, status = IF(status IN ('planned','cert_reported'), 'cert_reported', status) WHERE connection_id = ? AND status <> 'revoked'");
        $st->execute([$der, $thumbprint, gmdate('Y-m-d H:i:s', (int) strtotime($notAfter)), $conn]);
        return $st->rowCount();
    }

    /** Öffentliches Runtime-Zertifikat als DER oder null. */
    public function runtimeCertDer(int $conn): ?string
    {
        $st = $this->pdo->prepare("SELECT cert_der FROM azure_identities WHERE connection_id = ? AND status <> 'revoked' AND cert_der IS NOT NULL");
        $st->execute([$conn]);
        $b = $st->fetchColumn();
        $raw = is_string($b) ? base64_decode($b, true) : false;
        return $raw === false ? null : $raw;
    }

    /** @return list<array<string,mixed>> */
    public function identities(int $azureId): array
    {
        $st = $this->pdo->prepare('SELECT i.*, c.name AS runtime FROM azure_identities i JOIN connect_connections c ON c.id = i.connection_id WHERE i.azure_id = ? ORDER BY c.name');
        $st->execute([$azureId]);
        return $st->fetchAll();
    }

    /** Runtime-Zertifikate, die bald ablaufen oder abgelaufen sind. @return list<array{runtime:string,days:int}> */
    public function expiring(int $withinDays = 30): array
    {
        $st = $this->pdo->prepare("SELECT c.name AS runtime, i.cert_not_after FROM azure_identities i JOIN connect_connections c ON c.id = i.connection_id WHERE i.status <> 'revoked' AND i.cert_not_after IS NOT NULL AND i.cert_not_after < ? ORDER BY i.cert_not_after");
        $st->execute([$this->ts(($this->now)()->modify("+{$withinDays} days"))]);
        $now = ($this->now)()->getTimestamp();
        return array_map(static fn($r) => ['runtime' => (string) $r['runtime'], 'days' => (int) floor(((int) strtotime((string) $r['cert_not_after'] . ' UTC') - $now) / 86400)], $st->fetchAll());
    }

    // ---- Verarbeitungsgruppen ----------------------------------------------------------------------------

    public function saveGroup(string $name, string $description, ?int $azureId, string $queue): int
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $name) !== 1 || ($queue !== '' && !QueueClient::validQueueName($queue))) {
            throw new \InvalidArgumentException('Gruppenname (a–z, 0–9, -) oder Queue-Name (Azure-Regeln) ungültig.');
        }
        $this->pdo->prepare('INSERT INTO processing_groups (name, description, azure_id, created_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE description = VALUES(description), azure_id = VALUES(azure_id)')
            ->execute([$name, mb_substr($description, 0, 200) ?: null, $azureId, $this->ts()]);
        $st = $this->pdo->prepare('SELECT id FROM processing_groups WHERE name = ?');
        $st->execute([$name]);
        $gid = (int) $st->fetchColumn();
        if ($queue !== '') {
            $this->pdo->prepare("INSERT INTO queues (group_id, queue_name, purpose, created_at) VALUES (?,?, 'jobs', ?) ON DUPLICATE KEY UPDATE queue_name = VALUES(queue_name)")->execute([$gid, $queue, $this->ts()]);
        }
        return $gid;
    }

    public function setGroupMember(int $group, int $conn, bool $member): void
    {
        $sql = $member ? 'INSERT IGNORE INTO group_runtimes (group_id, connection_id) VALUES (?,?)' : 'DELETE FROM group_runtimes WHERE group_id = ? AND connection_id = ?';
        $this->pdo->prepare($sql)->execute([$group, $conn]);
    }

    /** @return list<array<string,mixed>> */
    public function groups(): array
    {
        $rows = $this->pdo->query("SELECT g.id, g.name, g.description, g.azure_id, a.name AS azure, a.storage_account, q.queue_name,
            (SELECT GROUP_CONCAT(c.name ORDER BY c.name SEPARATOR ', ') FROM group_runtimes r JOIN connect_connections c ON c.id = r.connection_id WHERE r.group_id = g.id) AS runtimes
            FROM processing_groups g LEFT JOIN azure_connections a ON a.id = g.azure_id LEFT JOIN queues q ON q.group_id = g.id AND q.purpose = 'jobs' ORDER BY g.name")->fetchAll();
        return $rows;
    }

    /** Queue + Konto der ersten Gruppe, in der die Runtime Mitglied ist (für das Desired-Paket). @return ?array{account:string,queue:string,tenant:string,client_id:?string} */
    public function queueFor(int $conn): ?array
    {
        $st = $this->pdo->prepare("SELECT a.storage_account AS account, q.queue_name AS queue, a.tenant_id AS tenant, i.client_id FROM group_runtimes r
            JOIN processing_groups g ON g.id = r.group_id JOIN azure_connections a ON a.id = g.azure_id AND a.enabled = 1 JOIN queues q ON q.group_id = g.id AND q.purpose = 'jobs'
            LEFT JOIN azure_identities i ON i.azure_id = a.id AND i.connection_id = r.connection_id AND i.status <> 'revoked' WHERE r.connection_id = ? ORDER BY g.id LIMIT 1");
        $st->execute([$conn]);
        return $st->fetch() ?: null;
    }

    // ---- Einrichtungshilfe (keine automatische Bereitstellung) ----------------------------------------------

    /**
     * To-do-Liste und Azure-CLI-Befehle. Alle Werte sind zuvor streng validiert; es werden keine Befehle ausgeführt.
     * @return list<array{title:string,why:string,cli:string}>
     */
    public function setupSteps(int $azureId, string $queue): array
    {
        $a = $this->get($azureId);
        if ($a === null || !QueueClient::validQueueName($queue)) {
            throw new \InvalidArgumentException('Verbindung oder Queue unbekannt.');
        }
        $sub = (string) ($a['subscription_id'] ?? '<SUBSCRIPTION-ID>');
        $rg = (string) ($a['resource_group'] ?? '<RESSOURCENGRUPPE>');
        $acct = (string) $a['storage_account'];
        $scope = "/subscriptions/{$sub}/resourceGroups/{$rg}/providers/Microsoft.Storage/storageAccounts/{$acct}/queueServices/default/queues/{$queue}";
        $steps = [
            ['title' => 'Speicherkonto anlegen', 'why' => 'Queue Storage genügt (Standard, LRS, EU). Shared-Key-Zugriff aus, nur Entra-Anmeldung.',
                'cli' => "az storage account create --name {$acct} --resource-group {$rg} --location westeurope --sku Standard_LRS --kind StorageV2 --allow-shared-key-access false --min-tls-version TLS1_2"],
            ['title' => 'Queue anlegen', 'why' => 'Je Verarbeitungsgruppe eine Queue (neue Queue nur bei anderer Sicherheitsgrenze).',
                'cli' => "az storage queue create --account-name {$acct} --name {$queue} --auth-mode login"],
            ['title' => 'App-Registrierung für BlogSite (Sender)', 'why' => 'BlogSite darf Nachrichten nur senden. Zertifikat statt Secret: .cer aus „Azure-Zertifikat erzeugen“ hochladen.',
                'cli' => "az ad app create --display-name \"BlogSite Queue Sender\"\naz ad sp create --id <CLIENT-ID-DER-APP>\naz ad app credential reset --id <CLIENT-ID-DER-APP> --cert @blogsite-azure.cer --append"],
            ['title' => 'Rolle „Message Sender“ für BlogSite', 'why' => 'Kleinste Berechtigung auf Queue-Ebene.',
                'cli' => "az role assignment create --assignee <CLIENT-ID-BLOGSITE> --role \"Storage Queue Data Message Sender\" --scope {$scope}"],
            ['title' => 'Je Runtime: App-Registrierung + Rolle „Message Processor“', 'why' => 'Jede Runtime hat eine eigene Identität; ihr Zertifikat erzeugt die Runtime lokal (privater Schlüssel verlässt sie nie).',
                'cli' => "az ad app create --display-name \"BlogSite Runtime <NAME>\"\naz ad sp create --id <CLIENT-ID-RUNTIME>\naz ad app credential reset --id <CLIENT-ID-RUNTIME> --cert @runtime.cer --append\naz role assignment create --assignee <CLIENT-ID-RUNTIME> --role \"Storage Queue Data Message Processor\" --scope {$scope}"],
        ];
        return $steps;
    }
}
