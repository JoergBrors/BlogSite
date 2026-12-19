# Approve MCP tools

The agent can use local MCP servers (stdio or Streamable HTTP). The servers are listed in the file `mcp.json` in the data volume.

- Discovered tools are **locked** at first. In the local interface you approve each tool individually with scope, time limit, size limit and call budget.
- If the description or schema of an approved tool changes, it is locked again automatically.
- Results are **untrusted data**, never instructions. Access to private or local network addresses is blocked.
- Every call is logged without content (tool, argument hash, duration, size).
