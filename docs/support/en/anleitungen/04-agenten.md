# Agents

Agents pick up jobs (research, summaries) and deliver **drafts** for human review. They only have the permissions “claim job” and “deliver result” – never publishing or scheduling.

Profiles: `connect` (connection only), `worker`/`research` (process jobs), `mcp` (MCP gateway), `all-in-one`. The `crawler` profile is not available yet.

An agent definition is plain configuration (task, provider, allowed sources and tools, limits). It always requires review of the results. Private content is not sent to AI providers.
