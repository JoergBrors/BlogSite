# Agent configuration

| Variable | Meaning | Default |
|---|---|---|
| `AGENT_PROFILE` | `connect`, `worker`, `research`, `mcp`, `all-in-one` | `connect` |
| `AGENT_UI_PORT` | Port of the local interface | `8787` |
| `AGENT_UI_BIND` | Bind address (loopback only recommended) | `127.0.0.1` |
| `AGENT_DATA_DIR` | Data directory | `/data` |
| `ANTHROPIC_API_KEY`, `OPENAI_API_KEY` | Provider access, from the environment only | – |

MCP servers and allowed hosts are listed in `mcp.json` in the data directory.
