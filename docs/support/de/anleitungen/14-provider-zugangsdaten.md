# Provider-Zugangsdaten

Agenten rufen KI-Anbieter mit eigenen Zugangsdaten auf. Diese gehören **nur in die Umgebung des Containers oder Runners**, nie in BlogSite, nie in Git, nie in ein Image und nie in eine Agentendefinition.

| Anbieter | Variable | Weitere Angaben |
|---|---|---|
| OpenAI | `OPENAI_API_KEY` | Modellname in der Agentendefinition |
| Anthropic | `ANTHROPIC_API_KEY` | Modellname in der Agentendefinition |
| Google (Gemini) | `GOOGLE_API_KEY` | Modellname in der Agentendefinition |
| Azure AI Foundry | `AZURE_AI_API_KEY`, `AZURE_AI_ENDPOINT` | Bereitstellungsname als Modell; der Endpunkt muss `https://<name>.openai.azure.com` (oder `services.ai.azure.com`) sein |

## So setzt du sie

1. Docker Desktop: in der Compose-Datei unter `environment` den Namen der Variable eintragen und den Wert aus einer lokalen `.env`-Datei (nicht im Repository) oder einem Docker-Secret lesen.
2. Starte den Agent neu. Die lokale Oberfläche zeigt je Variable nur „gesetzt“ oder „nicht gesetzt“, nie den Wert.
3. Lege den Agenten unter „Agenten“ an und wähle den Anbieter.

## Wichtig

- Private Entwürfe und Inhalte gehen nie an Anbieter; Agenten erhalten nur ihre Anweisungen und öffentliche Quellen.
- Setze Ausgabenlimits beim Anbieter und im Agenten (Kostenlimit je Lauf).
- Bei Verdacht auf Offenlegung: Schlüssel beim Anbieter sofort widerrufen und neu setzen.
- Die Agent-Verbindung zu BlogSite braucht diese Schlüssel nicht; sie nutzt ein eigenes Zertifikat.
