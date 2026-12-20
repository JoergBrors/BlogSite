# Agents

An agent is a program on your computer (Docker container) that works **on its own schedule** and **pushes** its results to BlogSite. BlogSite starts nothing and pulls nothing; it needs neither cron nor a GitHub runner. Results arrive as **encrypted drafts** for human review; agents never publish.

## Who leads what?
- **The agent** owns definitions, schedules, runs, retries and limits. Everything lives in a local database in the data volume (`agent.db`).
- **BlogSite** owns the connection, certificate, permissions, monitoring, receiving results, review and publishing. In the admin area under “Schedules and jobs” you only see what the agent reported: state, last contact, last run and – only while its scheduler is running – the next run.

## Create an agent
Local interface, area **Agenten**: name, task, instructions, provider (OpenAI, Anthropic, Google, Azure AI Foundry), sources, approved MCP tools, recipient keys (age) and limits. Area **Zeitpläne**: interval (5–1440 minutes), daily, weekly, cron (five fields, at most every 5 minutes) or manual only, with a time zone. Daylight saving time is handled: a skipped local time runs at the first valid moment, a repeated one runs once.

The local interface has twelve areas: Overview, Connections, Agents, Schedules, Running jobs, Run history, Providers, MCP servers, MCP tools, Pending transfers, Certificates and Diagnostics. Credentials are never shown.

## Control commands from BlogSite
In the admin area you can trigger **Run now**, **Pause**, **Resume**, **Cancel run**, **Refresh status** and **Request diagnostics** per agent. The agent fetches commands at its next sync (about every 20 seconds), runs each exactly once and acknowledges it. A command is valid for 24 hours.

## When something fails
- **Server unreachable:** the agent keeps working. Results wait in “Pending transfers” and are resent with retries; nothing is lost and nothing is created twice (every run has a fixed identity).
- **Agent was off:** at start it catches up at most one missed run, and only within the configured catch-up window.
- **Execution grant:** on every successful sync BlogSite issues a grant for 72 hours. If it expires (long offline, revoked connection), no new paid runs start. Local test runs with the mock provider remain possible.
- **Connection revoked:** the agent stops transferring and says so in the interface.

## Profiles
`connect` (connection only), `worker`/`research` (execute runs), `mcp` (MCP gateway), `crawler` (checks only the https sources named in an agent, public addresses only), `all-in-one`.

## Without Docker, for example Azure Functions
A timer trigger in Azure can run the agent too, as long as it uses the same interface: pair, sync regularly and send results signed (see the Connect API). The schedule then lives in the function's timer; BlogSite shows reported data like for any other agent.

An agent definition is plain configuration. Private content is not sent to AI providers.
