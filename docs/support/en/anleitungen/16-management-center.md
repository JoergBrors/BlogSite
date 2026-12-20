# Management Center, cockpit and monitoring

The **Management Center** is the BlogSite administration. Navigation is on the left (Operations, Agent platform, Editorial, Security, System); at the bottom you switch theme (light, dark, system) and collapse the sidebar. On a phone the menu opens with the button at the top. You only see areas your role allows.

## Cockpit
**Operations → Cockpit** shows runtimes online, components (active, paused, setup required), jobs, failures, open review tasks, transfers, configuration drift, certificates and AI cost. “Needs attention” lists only what you must act on, with a link. Anything not reported shows “not available” and is never shown as 0. The former system status is under **System → System status**.

## Monitoring and monitor mode
**Operations → Monitoring** shows CPU, memory and storage per runtime over time (hour, 24 hours, week, month), each with a table alternative. Only technical numbers are collected; content, prompts and sources are never sent. Raw values are kept 7 days, hourly values 90 days.

You can filter by runtime, component and provider. The runtime detail page has tabs (overview, components, users, configuration, monitoring, diagnostics, certificates, history).

**Full-screen monitor mode** hides the navigation and suits a second screen. It is read-only, refreshes every 10, 30 or 60 seconds and shows data freshness. If a refresh fails it says the data is not current. When your session expires the page reloads and asks you to sign in. Optionally “Rotate view” cycles through the runtimes every 15 seconds. “End monitor mode” returns.

## Creating a component (wizard)
**Agent platform → Components → New component.** The tabs walk you through type and name, task, schedule, sources, MCP tools and security. Then assign it to a runtime. If something is missing (for example a recipient key) the component shows **Setup required**: it starts no runs and causes no cost until you fix it.

## Component detail
The detail page has tabs for overview, configuration, schedule, sources, MCP tools, security, run history, cost and versions. **Cost** separates *measured* (reported by the runtime), *no figure* and *estimated*. The estimate is only the average of measured runs times the number of runs without a figure and is never part of the measured total. **Duplicate** creates an unassigned copy. **Archive** hides the component (the runtime stops it after the current run, history is kept); restore it under “Show archived”.

## Schedule editor
Choose manual, every X minutes (minimum 5), daily, specific weekdays or cron. A summary describes the plan in words. Several weekdays are stored as cron (Sunday = 0). The time zone is that of the runtime.

## Recipient keys
Under **Agent platform → Recipient keys** you manage **public** age keys (`age1…`). Results are encrypted with them before they reach BlogSite. Never enter a private key (it is rejected). **Replacing** a key creates a new version of every affected component.

**Local approval:** the runtime applies new or changed recipient keys only after you approve them in the local interface under “Connections → Central configuration”. Until then the last valid configuration keeps running.

## Local agent cockpit
The local agent home page uses the same status colours: connection, components, running jobs, failures in the last 24 hours, transfers, central configuration, resources and a component list. It loads nothing from the internet.

## Troubleshooting
- **“Setup required”:** choose recipient keys or store the provider secret locally.
- **“Waiting for approval”:** open the local interface, review and confirm.
- **Monitoring empty:** the runtime needs a current agent version and must sync; older versions report no metrics.
