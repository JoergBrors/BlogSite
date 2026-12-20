# Central management and multiple components

BlogSite manages agents **centrally** (desired state); **execution** stays **distributed** on your machine (reported state). BlogSite never starts anything itself.

## Runtime and component
- **Runtime**: the paired program (for example a Docker container) with its own certificate. One runtime runs several components.
- **Component (workload)**: a task such as an OpenAI, Anthropic, Google, Foundry, research, crawler, MCP or source-watch component. It has **no certificate of its own** and is assigned to a runtime.

Pair a runtime **once** (Admin → Connections) and add more components under **Components**. They appear automatically after the next sync (about 20 seconds); the runtime confirms the applied version.

## Assignment and moving
A component runs on exactly one runtime. When you move it, the old runtime finishes its running job, releases it and reports that; only then does the new one activate it. Nothing runs twice. “Force” needs confirmation and is only for an unreachable old runtime.

## Providers and credentials
Provider profiles hold provider, model, allowed endpoints, cost limit and only the **name** of a secret (reference). You store the value locally: environment variable `BLOGSITE_SECRET_<NAME>` or file `/run/secrets/<name>`. BlogSite learns only whether the secret exists. If it is missing, the run ends in a controlled way with “secret_missing”.

## Local approval of critical values
New provider endpoints, source hosts and tools are applied only after **local approval** (“Central configuration” in the local interface). Until then the last valid version stays active. Central configuration cannot widen local limits.

## Roles and local sign-in
Roles: Platform Administrator, Runtime Administrator, Workload Administrator, Workload Operator, MCP Administrator, Security Administrator, Auditor, Viewer. The user list per runtime is synced. You sign in to the local interface with Microsoft Entra ID (your own app registration as a public client, redirect `http://localhost:<port>/auth/callback`, no secrets). The start token is for first setup only. The **recovery passphrase** is shown once and gives emergency access; after 5 failed attempts it is locked for 10 minutes. If the runtime is offline for more than 12 hours, only emergency access remains.

## MCP requests
Centrally defined MCP servers and tools are **requests**: the runtime shows them but allows them only if approved locally. MCP results are untrusted.

## Converting existing connections
Old connections of type OpenAI, Google and so on stay valid. The “Convert to component” assistant turns one into a component on an existing runtime after explicit confirmation and revokes the old connection. Locally created agents can be proposed to the control plane (never secrets or results).

## Diagnostics
Admin shows per runtime the desired and applied version, configuration state (“synced”, “awaiting approval”, error), capabilities, jobs and transfers. Locally: the Diagnostics area. Updates, backup and restore: see the respective guides; the data volume holds configuration, history and certificate.
