# Azure-Queue und MCP-Plattform einrichten

Diese Anleitung beschreibt die Aufträge über Azure Queue Storage und den öffentlichen MCP-Endpunkt `https://www.brors.org/mcp`. Die Azure-Ressourcen legst du selbst an; BlogSite erzeugt sie nie automatisch.

## Datenschutzgrenzen
- Über MCP eingehende Eingaben gelten als **öffentlich**. Private Inhalte gehören nicht hinein.
- Die Queue enthält nur neutrale Metadaten und eine Auftrags-ID, nie Passwörter, Tokens, Schlüssel oder Texte.
- Agenten und MCP **veröffentlichen nie**. Ein Mensch übernimmt Ergebnisse und veröffentlicht ausdrücklich.
- Private Schlüssel (Azure-Zertifikat, age) verlassen die Runtime nie und liegen weder auf STRATO noch in Azure.

## Azure einrichten
1. Storage Account (Standard, LRS, EU) und eine Queue anlegen; Shared-Key-Zugriff deaktivieren.
2. Im Management Center unter **Azure** die Verbindung anlegen (Tenant, Account, Queue, Client-ID). BlogSite zeigt die nötigen Azure-CLI-Befehle.
3. BlogSite-Zertifikat erzeugen und in der Entra-App hinterlegen; Rolle *Storage Queue Data Message Sender* auf die Queue.
4. Je Agent-Runtime im lokalen Bereich **Azure-Queue** ein Zertifikat erzeugen (der private Schlüssel bleibt lokal), öffentlich in einer eigenen Entra-App hinterlegen; Rolle *Message Processor*.
5. Auf der Seite **Azure** zeigt der **Einrichtungsstatus** je Schritt „Erledigt“ oder „Offen“. Mit **Verbindung testen** prüft BlogSite Konfiguration, Zertifikat, Entra-Anmeldung und Queue-Zugriff und sendet dabei eine neutrale Testnachricht (60 Sekunden Lebensdauer, kein Auftrag). Mit **Runtime testen** prüft die Runtime ihren eigenen Zugriff; das Ergebnis erscheint dort und unter **Prüfungen**.
6. Die Azure-Seite folgt dieser Reihenfolge (1 Verbindung, 2 Einrichtung in Azure, 3 Gruppen und Queue, 4 Runtimes, 5 Status, 6 Test). Das öffentliche Runtime-Zertifikat (.cer) lässt sich in der Agent-Oberfläche (Bereich Azure-Queue) und – nach „Zertifikat erzeugen“ – auch in BlogSite herunterladen; der private Schlüssel nie.
6. Verbindungen und Gruppen lassen sich über **Bearbeiten** ändern und über **Löschen …** (mit Bestätigung) entfernen. In Azure ändert sich dabei nichts.

## MCP-Client verbinden
Unter **MCP-Plattform** ein persönliches Token erzeugen (wird einmal angezeigt, höchstens 90 Tage gültig) oder den Client per OAuth (Code mit PKCE S256) anmelden; die Zustimmung erfordert deinen BlogSite-Login. Werkzeuge sind einzeln freigebbar; `article_create_draft` ist standardmäßig aus. Die Kompatibilität mit echten Clients wurde noch nicht praktisch geprüft.

Werkzeuge (Auswahl): Lesen `article_search`, `article_get_public`, `article_list_topics`, `article_list_categories`; Entwurf und Überarbeitung `article_create_draft`, `article_request_revision` (neuer Entwurf zu einem veröffentlichten Artikel, der Artikel selbst bleibt unverändert); Review `article_request_review` (Prüfhinweise für Menschen: Fakten, Stil, Aufbau, Quellen); Aufträge `job_get_status`, `job_get_result`, `job_cancel`. Schreibende Werkzeuge sind zunächst aus und brauchen das Recht `drafts:write` (Rolle BlogSite.Author oder BlogSite.Editor). Veröffentlicht wird nie über MCP.

Ergebnisse (auch Überarbeitung und Review) erscheinen unter **Arbeitsbereich → Agenten-Ergebnisse**. „Ansehen“ zeigt Art, Artikel, Schwerpunkt bzw. Anweisung und den Auftrag; das Chiffrat selbst liest du lokal. Ein Review markierst du nach dem Abarbeiten als „Review abgearbeitet“, eine Überarbeitung übernimmst du als Entwurf.

Ergebnisse öffentlicher MCP-Aufträge sind derzeit **unverschlüsselt** (ADR-CONNECT-013): Der Text erscheint direkt unter „Ergebnis ansehen“ und lässt sich als .md laden. Die Verschlüsselung schaltest du unter **MCP-Plattform → Verarbeitungsgruppe festlegen → „Ergebnisse mit age verschlüsseln“** wieder ein. Entwürfe in BlogSite bleiben immer verschlüsselt; Klartext-Ergebnisse fügst du in der Autoren-App ein.

## Agent-Installation: neue Optionen
- Windows (MSI): Properties `UI_PORT`, `AGENT_NAME`, `AGENT_PROFILE`, z. B. `msiexec /i agent.msi UI_PORT=8790 AGENT_NAME=Redaktion`.
- Debian: Fragen per debconf, vorbelegbar mit Preseed; Werte stehen in `/etc/blogsite-agent/agent.env`.
- Docker: `AGENT_IMAGE` ist Pflicht (feste Version, kein `latest`); `AGENT_UI_PORT` und `AGENT_NAME` sind optional.
- Ist der Port belegt, endet der Agent mit einer Meldung (Exit-Code 3).

## Artikel gezielt und verlustfrei lesen

Der öffentliche MCP, die öffentliche REST-API und der geschützte MCP liefern Artikel seitenweise und prüfbar: `article_get_version` (Version und Hashes ohne Inhalt), `article_get_outline` (Inhaltsverzeichnis), `article_get_section` (ein Kapitel), `article_get_content` (vollständig, Markdown, Text oder HTML), dazu Quellen und Medien. Der `contentHash` (SHA-256) gilt für die vollständige Darstellung; die Konkatenation aller Seiten ergibt sie exakt. Cursor sind signiert und an Artikel, Version und Format gebunden; ändert oder entfernt sich der Artikel, endet die Paginierung mit einem Hinweis. Für Überarbeitungen übergibst du `expectedVersion`, `expectedContentHash` und `idempotencyKey` aus `article_get_version`; bei Abweichung lehnt BlogSite mit `version_conflict` ab. Veröffentlicht wird nie automatisch.

## Sicherung
Die neuen Tabellen (Azure, Verarbeitungsgruppen, Aufträge, MCP-Clients/Tokens) sind Teil der normalen Datenbanksicherung; Tokens liegen nur als Hash vor.
