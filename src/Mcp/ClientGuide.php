<?php
declare(strict_types=1);

namespace BlogSite\Mcp;

/**
 * Daten für den geführten Client-Assistenten (nur Anleitung, keine Zugangsdaten, keine Aufrufe nach außen).
 * Bezeichnungen in fremden Oberflächen ändern sich; die Schritte beschreiben deshalb nur das Vorgehen.
 */
final class ClientGuide
{
    public const PROFILES = ['research_reader', 'research_author', 'catalog_engineer'];

    /** @return array<string,array{label:string,steps:list<string>}> */
    public static function kinds(): array
    {
        return [
            'chatgpt' => ['label' => 'ChatGPT', 'steps' => [
                'In ChatGPT die Einstellungen öffnen und den Bereich für Apps beziehungsweise Connectors wählen; benutzerdefinierte MCP-Server brauchen dort den Entwicklermodus.',
                'Einen neuen MCP-Server hinzufügen und die MCP-Adresse aus diesem Assistenten eintragen.',
                'Als Authentifizierung OAuth wählen. Client-ID und Geheimnis bleiben leer: BlogSite registriert den Client automatisch (Dynamic Client Registration).',
                'Die Anmeldung bei BlogSite bestätigen und auf der Zustimmungsseite die Rechte prüfen.',
            ]],
            'claude' => ['label' => 'Claude', 'steps' => [
                'In Claude die Einstellungen öffnen und unter Connectors einen benutzerdefinierten Connector hinzufügen.',
                'Die MCP-Adresse aus diesem Assistenten eintragen; erweiterte Felder für Client-ID und Geheimnis leer lassen.',
                'Verbinden wählen, bei BlogSite anmelden und auf der Zustimmungsseite die Rechte prüfen.',
            ]],
            'editor' => ['label' => 'Editor oder Entwicklungsumgebung (VS Code, Cursor u. a.)', 'steps' => [
                'In der MCP-Konfiguration des Editors einen Server vom Typ „http“ (Streamable HTTP) anlegen und die MCP-Adresse eintragen.',
                'Beim ersten Aufruf öffnet der Editor den Browser für die OAuth-Anmeldung; alternativ ein persönliches Token unter MCP-Plattform → Tokens erzeugen und als Bearer-Header eintragen.',
                'Persönliche Tokens nie in Dateien ablegen, die ins Repository gelangen.',
            ]],
            'other' => ['label' => 'Anderer MCP-Client', 'steps' => [
                'Den Client mit der MCP-Adresse und OAuth 2.1 (Code-Fluss mit PKCE) konfigurieren; die Metadaten-Adressen unten enthalten alle Endpunkte.',
                'Clients ohne OAuth-Unterstützung verwenden ein persönliches Token (MCP-Plattform → Tokens).',
            ]],
        ];
    }

    public static function kind(string $id): string
    {
        return isset(self::kinds()[$id]) ? $id : 'chatgpt';
    }

    public static function profile(string $id): string
    {
        return in_array($id, self::PROFILES, true) ? $id : 'research_reader';
    }

    /** Endpunkte, die der Client braucht. @return array<string,string> */
    public static function endpoints(string $base): array
    {
        $b = rtrim($base, '/');
        return ['MCP-Adresse' => $b . '/mcp', 'Ressourcen-Metadaten' => $b . '/.well-known/oauth-protected-resource/mcp', 'Autorisierungsserver-Metadaten' => $b . '/.well-known/oauth-authorization-server'];
    }
}
