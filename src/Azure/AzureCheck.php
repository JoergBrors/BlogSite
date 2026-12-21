<?php
declare(strict_types=1);

namespace BlogSite\Azure;

/**
 * Verbindungstest für den BlogSite-Sender (ADR-INFRA-008/009): prüft Konfiguration, Zertifikat, Entra-Token und Queue-Zugriff.
 * Sendet genau eine neutrale Testnachricht mit kurzer Lebensdauer (kein Auftrag; eine Runtime verwirft sie als ungültig).
 * Ergebnisse enthalten nie Tokens, Schlüssel oder Antwortinhalte.
 */
final class AzureCheck
{
    public const TTL_SECONDS = 60;

    /**
     * @param array<string,mixed> $azure Zeile aus azure_connections
     * @param ?\Closure $token liefert ein Storage-Token (null = kein Zertifikat/keine Client-ID)
     * @return list<array{key:string,label:string,ok:?bool,detail:string}> ok=null: übersprungen
     */
    public static function run(array $azure, string $queue, ?\Closure $token, ?QueueClient $client): array
    {
        $steps = [];
        $failed = false;
        $add = static function (string $key, string $label, bool $ok, string $detail) use (&$steps, &$failed): void {
            $steps[] = ['key' => $key, 'label' => $label, 'ok' => $failed ? null : $ok, 'detail' => $failed ? 'Übersprungen, weil ein vorheriger Schritt fehlgeschlagen ist.' : $detail];
            $failed = $failed || !$ok;
        };
        $hasClient = (string) ($azure['sender_client_id'] ?? '') !== '';
        $hasQueue = $queue !== '' && QueueClient::validQueueName($queue);
        $add('config', 'Konfiguration vollständig', $hasClient && $hasQueue && (int) ($azure['enabled'] ?? 0) === 1,
            !$hasClient ? 'Die Client-ID der BlogSite-Sender-App fehlt.' : (!$hasQueue ? 'Der Verbindung ist keine gültige Queue zugeordnet (Verarbeitungsgruppe mit Queue anlegen).' : ((int) ($azure['enabled'] ?? 0) === 1 ? 'Client-ID und Queue sind eingetragen.' : 'Die Verbindung ist deaktiviert.')));
        $add('cert', 'Sender-Zertifikat vorhanden', $token !== null, $token !== null ? 'Zertifikat und Schlüssel sind auf dem Server hinterlegt (Schlüsselinhalt wird nie angezeigt).' : 'Kein Azure-Zertifikat aktiv: unter Einstellungen → Zertifikate „Azure-Queue-App“ erzeugen und aktivieren.');
        $tokenOk = false;
        if (!$failed && $token !== null) {
            try {
                $token();
                $tokenOk = true;
            } catch (\Throwable $e) {
                $code = preg_match('/AADSTS\d{4,7}/', $e->getMessage(), $m) === 1 ? ' (' . $m[0] . ')' : '';
                $add('token', 'Anmeldung bei Entra ID mit Zertifikat', false, 'Abgelehnt' . $code . ': Mandanten-ID, Client-ID und das in der App-Registrierung hochgeladene Zertifikat prüfen.');
            }
        }
        if ($tokenOk) {
            $add('token', 'Anmeldung bei Entra ID mit Zertifikat', true, 'Token für Azure Storage erhalten.');
        } elseif (!$failed || count($steps) < 3) {
            $add('token', 'Anmeldung bei Entra ID mit Zertifikat', false, 'Nicht möglich.');
        }
        if (!$failed && $client !== null) {
            try {
                $client->put($queue, json_encode(['probe' => 'blogsite-verbindungstest', 'synthetic' => true], JSON_THROW_ON_ERROR), self::TTL_SECONDS);
                $add('send', 'Testnachricht senden', true, 'Gesendet an Queue „' . $queue . '“ (Lebensdauer ' . self::TTL_SECONDS . ' s, wird nicht verarbeitet).');
            } catch (\Throwable) {
                $add('send', 'Testnachricht senden', false, 'Senden abgelehnt: Rolle „Storage Queue Data Message Sender“ der Sender-App auf der Queue und Name von Speicherkonto und Queue prüfen.');
            }
        }
        if (!$failed && $client !== null) {
            try {
                $add('count', 'Queue lesbar (ungefähre Länge)', true, 'ungefähr ' . $client->approximateCount($queue) . ' Nachricht(en) in der Queue.');
            } catch (\Throwable) {
                $add('count', 'Queue lesbar (ungefähre Länge)', false, 'Länge nicht abrufbar (Senden funktioniert trotzdem; für die Länge braucht die Sender-App zusätzlich Lesezugriff).');
            }
        }
        return $steps;
    }
}
