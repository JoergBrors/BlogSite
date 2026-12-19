# Agents

Agents pick up jobs (research, summaries) and deliver **drafts** for human review. They only have the permissions “claim job” and “deliver result” – never publishing or scheduling.

Profiles: `connect` (connection only), `worker`/`research` (process jobs), `mcp` (MCP gateway), `all-in-one`. The `crawler` profile only checks the https sources named in an agent (those hosts only, public addresses only). Create agents in the local interface under “Agenten”: name, task, instructions, provider (OpenAI, Anthropic, Google, Azure AI Foundry), sources, approved tools, schedule and limits. Human review is mandatory; agents never publish.

An agent definition is plain configuration (task, provider, allowed sources and tools, limits). It always requires review of the results. Private content is not sent to AI providers.
