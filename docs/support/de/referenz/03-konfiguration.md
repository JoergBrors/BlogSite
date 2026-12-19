# Konfiguration des Agenten

| Variable | Bedeutung | Standard |
|---|---|---|
| `AGENT_PROFILE` | `connect`, `worker`, `research`, `mcp`, `all-in-one` | `connect` |
| `AGENT_UI_PORT` | Port der lokalen Oberfläche | `8787` |
| `AGENT_UI_BIND` | Bind-Adresse (nur Loopback empfohlen) | `127.0.0.1` |
| `AGENT_DATA_DIR` | Datenverzeichnis | `/data` |
| `ANTHROPIC_API_KEY`, `OPENAI_API_KEY` | Provider-Zugang, nur aus der Umgebung | – |

MCP-Server und erlaubte Hosts stehen in `mcp.json` im Datenverzeichnis.
