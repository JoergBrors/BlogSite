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

## Agent users and local sign-in
Signing in to the local agent interface works **without Microsoft Entra ID**. No Entra app registration is needed.

**Invite (Administration → Security → Agent users):** enter name, email address, language, runtime and role. The invited person receives an email from `brors.net` and sets their own password (at least 12 characters, password managers welcome). A password is never generated or sent.

**Sign in:** choose “Sign in with BlogSite account” in the local interface. Enter email and password on the BlogSite page; a 6-digit security code follows by email (valid 5 minutes, single use, at most 5 attempts, a new code after 60 seconds at the earliest). The browser then returns to the local interface. The agent redeems the sign-in over its certificate-bound channel; it is valid for exactly this runtime.

**Roles per runtime:** Runtime Administrator, Workload Administrator, Operator, Provider Administrator, MCP Administrator, Security Administrator, Auditor, Viewer. Anything not allowed is denied.

**Locking, revoking, sessions:** role removal, lock and “End sessions” take effect with the next sync (about 20 seconds). Sessions end after 30 minutes idle or 8 hours. If the runtime has not synced for more than 30 minutes, sessions end; signing in again is not possible offline.

**Forgot password:** choose “Forgot password?” on the sign-in page. After a password change all sessions end.

**Emergency access (recovery):** a recovery passphrase is shown once and stored locally only as a hash. It is the only access without a connection to BlogSite; after 5 failed attempts it is locked for 10 minutes. The start token is for first setup only.

**Note:** password plus email code is not phishing-resistant. Always check that you sign in on your own BlogSite address.

## MCP requests
Centrally defined MCP servers and tools are **requests**: the runtime shows them but allows them only if approved locally. MCP results are untrusted.

## Converting existing connections
Old connections of type OpenAI, Google and so on stay valid. The “Convert to component” assistant turns one into a component on an existing runtime after explicit confirmation and revokes the old connection. Locally created agents can be proposed to the control plane (never secrets or results).

## Diagnostics
Admin shows per runtime the desired and applied version, configuration state (“synced”, “awaiting approval”, error), capabilities, jobs and transfers. Locally: the Diagnostics area. Updates, backup and restore: see the respective guides; the data volume holds configuration, history and certificate.
