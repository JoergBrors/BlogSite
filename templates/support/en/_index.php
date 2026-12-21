<?php
// Erzeugt von tools/build-support.php – nicht von Hand ändern.
return array (
  0 => 
  array (
    'slug' => 'erste-schritte',
    'group' => 'guides',
    'title' => 'Getting started',
    'text' => 'BlogSite consists of the website (PHP/MariaDB), optional agents (Docker) and the local Author App. Set up the website (setup wizard) and sign in to the admin area. Optional: connect an agent → Connect. Write articles in the Author App; private content is encrypted locally with age. Publishing requires human approval. Agents and apps can submit, never publish.',
  ),
  1 => 
  array (
    'slug' => 'connect',
    'group' => 'guides',
    'title' => 'Connect to BlogSite (Connect)',
    'text' => 'A connection pairs an agent or app with your BlogSite. Sign-in uses a certificate created on the device; the private key never leaves it. In the admin area under Connections, create a pairing code (valid 15 minutes, single use). In the agent (local interface) or the app, enter address, name and code and pair. Check the new connection in the admin area (compare the fingerprint) and confirm it. Until then it is “pending” and has no permissions. Certificates expire after at most 400 days and can be renewed before expiry. Revocation takes effect immediately.',
  ),
  2 => 
  array (
    'slug' => 'docker-desktop',
    'group' => 'guides',
    'title' => 'Run the agent with Docker Desktop',
    'text' => 'Install and start Docker Desktop. Use the Compose file from the downloads and run docker compose up -d. Open the link with the access token from docker logs (local interface, reachable only on this machine, port 8787). Pair as described under Connect. The container runs as a normal user with a read-only file system and no extra privileges. Provider keys (for example ANTHROPIC_API_KEY) are passed as environment variables only and are never stored or displayed. The data volume holds the connection key and the agent database (agent.db with definitions, schedules, runs and pending transfers) – protect it like a password and back it up while the container is stopped (see Backup and restore). The container reports its state at /healthz. Re-pairing or resetting the agent Re-pair (data is kept): Open the agent UI → Connections. If the agent is already paired, there is a Re-pair section. Create a new pairing code in BlogSite under Administration → Connections, enter it and confirm the new connection in BlogSite. If pairing fails, the existing connection stays unchanged. Please revoke or remove the old connection in BlogSite afterwards. Full reset (deletes keys and local state): docker compose -f agent/docker-compose.yml down docker volume rm <project>_agent-data # check the name with "docker volume ls" docker compose -f agent/docker-compose.yml up -d Then open the setup link from docker logs <container name> and pair again. Deleting the volume is irreversible; revoke the old connection in BlogSite afterwards.',
  ),
  3 => 
  array (
    'slug' => 'agenten',
    'group' => 'guides',
    'title' => 'Agents',
    'text' => 'An agent is a program on your computer (Docker container) that works on its own schedule and pushes its results to BlogSite. BlogSite starts nothing and pulls nothing; it needs neither cron nor a GitHub runner. Results arrive as encrypted drafts for human review; agents never publish. Who leads what? The agent owns definitions, schedules, runs, retries and limits. Everything lives in a local database in the data volume (agent.db). BlogSite owns the connection, certificate, permissions, monitoring, receiving results, review and publishing. In the admin area under “Schedules and jobs” you only see what the agent reported: state, last contact, last run and – only while its scheduler is running – the next run. Create an agent Local interface, area Agenten: name, task, instructions, provider (OpenAI, Anthropic, Google, Azure AI Foundry), sources, approved MCP tools, recipient keys (age) and limits. Area Zeitpläne: interval (5–1440 minutes), daily, weekly, cron (five fields, at most every 5 minutes) or manual only, with a time zone. Daylight saving time is handled: a skipped local time runs at the first valid moment, a repeated one runs once. The local interface has twelve areas: Overview, Connections, Agents, Schedules, Running jobs, Run history, Providers, MCP servers, MCP tools, Pending transfers, Certificates and Diagnostics. Credentials are never shown. Control commands from BlogSite In the admin area you can trigger Run now, Pause, Resume, Cancel run, Refresh status and Request diagnostics per agent. The agent fetches commands at its next sync (about every 20 seconds), runs each exactly once and acknowledges it. A command is valid for 24 hours. When something fails Server unreachable: the agent keeps working. Results wait in “Pending transfers” and are resent with retries; nothing is lost and nothing is created twice (every run has a fixed identity). Agent was off: at start it catches up at most one missed run, and only within the configured catch-up window. Execution grant: on every successful sync BlogSite issues a grant for 72 hours. If it expires (long offline, revoked connection), no new paid runs start. Local test runs with the mock provider remain possible. Connection revoked: the agent stops transferring and says so in the interface. Profiles connect (connection only), worker/research (execute runs), mcp (MCP gateway), crawler (checks only the https sources named in an agent, public addresses only), all-in-one. Without Docker, for example Azure Functions A timer trigger in Azure can run the agent too, as long as it uses the same interface: pair, sync regularly and send results signed (see the Connect API). The schedule then lives in the function\'s timer; BlogSite shows reported data like for any other agent. An agent definition is plain configuration. Private content is not sent to AI providers.',
  ),
  4 => 
  array (
    'slug' => 'mcp',
    'group' => 'guides',
    'title' => 'Approve MCP tools',
    'text' => 'The agent can use local MCP servers (stdio or Streamable HTTP). The servers are listed in the file mcp.json in the data volume. Discovered tools are locked at first. In the local interface you approve each tool individually with scope, time limit, size limit and call budget. If the description or schema of an approved tool changes, it is locked again automatically. Results are untrusted data, never instructions. Access to private or local network addresses is blocked. Every call is logged without content (tool, argument hash, duration, size).',
  ),
  5 => 
  array (
    'slug' => 'author-app',
    'group' => 'guides',
    'title' => 'Author App',
    'text' => 'The Author App runs locally in your browser and encrypts private drafts with age before they leave your computer. It loads no code from the BlogSite web space. Installation: ZIP from the downloads, verify the checksum, unpack and run node serve.mjs. There are two separate keys: the age key (content) and the connection key (sign-in to BlogSite). See Certificates and keys. A hosted variant is not equivalent to a verified local installation: whoever controls delivery can serve different code to the browser. Use the local variant for confidential content.',
  ),
  6 => 
  array (
    'slug' => 'zertifikate-und-schluessel',
    'group' => 'guides',
    'title' => 'Certificates and keys',
    'text' => 'Key Purpose Where it lives Backup age key encrypt/decrypt content local only, never on the server back up encrypted and offline; loss = private drafts unreadable Connection key sign-in to BlogSite device of the agent/app do not copy, re-pair when changing computers Connection certificates are valid for at most 400 days. Renewal creates a new key pair; the old key is kept until the first successful request with the new one. If you suspect theft: revoke the connection in the admin area and pair again.',
  ),
  7 => 
  array (
    'slug' => 'azure-static-web-app',
    'group' => 'guides',
    'title' => 'Author App as a Static Web App',
    'text' => 'Optionally, the Author App can run as a static site on Azure Static Web Apps – separate from the BlogSite web space. The repository contains a Bicep template (infra/author-app-static) and a manually triggered workflow. Nothing is deployed automatically. The site is served with a strict Content Security Policy and Subresource Integrity; connections are allowed only to explicitly configured BlogSite addresses. Note the limitation of the hosted variant under Author App.',
  ),
  8 => 
  array (
    'slug' => 'updates',
    'group' => 'guides',
    'title' => 'Updates',
    'text' => 'Read the release notes and compatibility under Downloads. Back up the database (Backup and restore). Upload the new version. Missing database migrations are applied automatically on the first request. Update the agent image: enter the new version (with digest) in the Compose file, run docker compose pull && docker compose up -d. The data volume and the connection are kept. Releases have checksums (SHA256SUMS) and a manifest; verify them before installing.',
  ),
  9 => 
  array (
    'slug' => 'backup-und-restore',
    'group' => 'guides',
    'title' => 'Backup and restore',
    'text' => 'Back up regularly: the database (dump), config/.env and config/certs/ (credentials, certificates – store them protected), the age key (encrypted, offline, separate from the computer). Do not copy: connection keys of agents and apps. After restoring on another machine, pair again. Test the restore at least once on a different system. Agent data volume The agent\'s data volume holds agent.db (definitions, schedules, runs, pending transfers). Back it up with the container stopped (docker compose stop) by copying the volume; the agent also makes its own backup before every database migration. After a restore the agent starts with the saved schedules; it catches up missed runs only within the catch-up window and resends pending transfers. Do not copy the connection key in the volume to other machines.',
  ),
  10 => 
  array (
    'slug' => 'fehlerbehebung',
    'group' => 'guides',
    'title' => 'Troubleshooting',
    'text' => 'Pairing rejected: the code expired (15 minutes), was already used or was mistyped – create a new code. “Rejected (revoked, disabled, expired or clock differs)”: check the connection status in the admin area; the device clock must be within ±2 minutes. Status stays “pending”: the connection must be confirmed in the admin area. Agent interface unreachable: is port 8787 in use? Use the link with the token from docker logs; it is reachable only via 127.0.0.1/localhost. No connection behind certain web hosts: some hosts strip unknown headers such as Signature. This is not yet conclusively verified for STRATO; if you suspect it, ask your host’s support.',
  ),
  11 => 
  array (
    'slug' => 'sicherheit',
    'group' => 'guides',
    'title' => 'Security',
    'text' => 'Private content exists on the server only as age ciphertext; the server never decrypts. Agents and apps can never publish; publishing needs human approval bound to version and checksum. Agent requests are signed (certificate, time window, one-time identifier against replay). Revocation takes effect immediately. Secrets (provider keys, private keys) are never in images, repository or logs. Please report vulnerabilities confidentially to the address in the imprint, not publicly.',
  ),
  12 => 
  array (
    'slug' => 'faq',
    'group' => 'guides',
    'title' => 'Frequently asked questions',
    'text' => 'Can an agent publish articles? No. What happens if I lose the age key? Private drafts stay unreadable; there is deliberately no second key. Does the agent need to be publicly reachable? No. It polls BlogSite; BlogSite never connects to it directly. Is my private content sent to AI providers? No.',
  ),
  13 => 
  array (
    'slug' => 'provider-zugangsdaten',
    'group' => 'guides',
    'title' => 'Provider credentials',
    'text' => 'Agents call AI providers with their own credentials. These belong only in the environment of the container or runner, never in BlogSite, never in Git, never in an image and never in an agent definition. Provider Variable Further settings OpenAI OPENAI_API_KEY Model name in the agent definition Anthropic ANTHROPIC_API_KEY Model name in the agent definition Google (Gemini) GOOGLE_API_KEY Model name in the agent definition Azure AI Foundry AZURE_AI_API_KEY, AZURE_AI_ENDPOINT Deployment name as model; the endpoint must be https://<name>.openai.azure.com (or services.ai.azure.com) How to set them Docker Desktop: list the variable name under environment in the Compose file and read the value from a local .env file (not in the repository) or a Docker secret. Restart the agent. The local interface only shows “set” or “not set” per variable, never the value. Create the agent under “Agenten” and choose the provider. Important Private drafts and content never go to providers; agents only receive their instructions and public sources. Set spending limits with the provider and in the agent (cost limit per run). If you suspect exposure: revoke the key with the provider immediately and set a new one. The agent connection to BlogSite does not need these keys; it uses its own certificate.',
  ),
  14 => 
  array (
    'slug' => 'zentrale-verwaltung',
    'group' => 'guides',
    'title' => 'Central management and multiple components',
    'text' => 'BlogSite manages agents centrally (desired state); execution stays distributed on your machine (reported state). BlogSite never starts anything itself. Runtime and component Runtime: the paired program (for example a Docker container) with its own certificate. One runtime runs several components. Component (workload): a task such as an OpenAI, Anthropic, Google, Foundry, research, crawler, MCP or source-watch component. It has no certificate of its own and is assigned to a runtime. Pair a runtime once (Admin → Connections) and add more components under Components. They appear automatically after the next sync (about 20 seconds); the runtime confirms the applied version. Assignment and moving A component runs on exactly one runtime. When you move it, the old runtime finishes its running job, releases it and reports that; only then does the new one activate it. Nothing runs twice. “Force” needs confirmation and is only for an unreachable old runtime. Providers and credentials Provider profiles hold provider, model, allowed endpoints, cost limit and only the name of a secret (reference). You store the value locally: environment variable BLOGSITE_SECRET_<NAME> or file /run/secrets/<name>. BlogSite learns only whether the secret exists. If it is missing, the run ends in a controlled way with “secret_missing”. Local approval of critical values New provider endpoints, source hosts and tools are applied only after local approval (“Central configuration” in the local interface). Until then the last valid version stays active. Central configuration cannot widen local limits. Agent users and local sign-in Signing in to the local agent interface works without Microsoft Entra ID. No Entra app registration is needed. Invite (Administration → Security → Agent users): enter name, email address, language, runtime and role. The invited person receives an email from brors.net and sets their own password (at least 12 characters, password managers welcome). A password is never generated or sent. Sign in: choose “Sign in with BlogSite account” in the local interface. Enter email and password on the BlogSite page; a 6-digit security code follows by email (valid 5 minutes, single use, at most 5 attempts, a new code at any time without waiting). The browser then returns to the local interface. The agent redeems the sign-in over its certificate-bound channel; it is valid for exactly this runtime. Roles per runtime: Runtime Administrator, Workload Administrator, Operator, Provider Administrator, MCP Administrator, Security Administrator, Auditor, Viewer. Anything not allowed is denied. Locking, revoking, sessions: role removal, lock and “End sessions” take effect with the next sync (about 20 seconds). Sessions end after 30 minutes idle or 8 hours. If the runtime has not synced for more than 30 minutes, sessions end; signing in again is not possible offline. Forgot password: choose “Forgot password?” on the sign-in page. After a password change all sessions end. Emergency access (recovery): a recovery passphrase is shown once and stored locally only as a hash. It is the only access without a connection to BlogSite; after 5 failed attempts it is locked for 10 minutes. The start token is for first setup only. Note: password plus email code is not phishing-resistant. Always check that you sign in on your own BlogSite address. MCP requests Centrally defined MCP servers and tools are requests: the runtime shows them but allows them only if approved locally. MCP results are untrusted. Converting existing connections Old connections of type OpenAI, Google and so on stay valid. The “Convert to component” assistant turns one into a component on an existing runtime after explicit confirmation and revokes the old connection. Locally created agents can be proposed to the control plane (never secrets or results). Diagnostics Admin shows per runtime the desired and applied version, configuration state (“synced”, “awaiting approval”, error), capabilities, jobs and transfers. Locally: the Diagnostics area. Updates, backup and restore: see the respective guides; the data volume holds configuration, history and certificate.',
  ),
  15 => 
  array (
    'slug' => 'management-center',
    'group' => 'guides',
    'title' => 'Management Center, cockpit and monitoring',
    'text' => 'The Management Center is the BlogSite administration. Navigation is on the left (Operations, Agent platform, Editorial, Security, System); at the bottom you switch theme (light, dark, system) and collapse the sidebar. On a phone the menu opens with the button at the top. You only see areas your role allows. Cockpit Operations → Cockpit shows runtimes online, components (active, paused, setup required), jobs, failures, open review tasks, transfers, configuration drift, certificates and AI cost. “Needs attention” lists only what you must act on, with a link. Anything not reported shows “not available” and is never shown as 0. The former system status is under System → System status. Monitoring and monitor mode Operations → Monitoring shows CPU, memory and storage per runtime over time (hour, 24 hours, week, month), each with a table alternative. Only technical numbers are collected; content, prompts and sources are never sent. Raw values are kept 7 days, hourly values 90 days. You can filter by runtime, component and provider. The runtime detail page has tabs (overview, components, users, configuration, monitoring, diagnostics, certificates, history). Full-screen monitor mode hides the navigation and suits a second screen. It is read-only, refreshes every 10, 30 or 60 seconds and shows data freshness. If a refresh fails it says the data is not current. When your session expires the page reloads and asks you to sign in. Optionally “Rotate view” cycles through the runtimes every 15 seconds. “End monitor mode” returns. Creating a component (wizard) Agent platform → Components → New component. The tabs walk you through type and name, task, schedule, sources, MCP tools and security. Then assign it to a runtime. If something is missing (for example a recipient key) the component shows Setup required: it starts no runs and causes no cost until you fix it. Component detail The detail page has tabs for overview, configuration, schedule, sources, MCP tools, security, run history, cost and versions. Cost separates measured (reported by the runtime), no figure and estimated. The estimate is only the average of measured runs times the number of runs without a figure and is never part of the measured total. Duplicate creates an unassigned copy. Archive hides the component (the runtime stops it after the current run, history is kept); restore it under “Show archived”. Schedule editor Choose manual, every X minutes (minimum 5), daily, specific weekdays or cron. A summary describes the plan in words. Several weekdays are stored as cron (Sunday = 0). The time zone is that of the runtime. Recipient keys Under Agent platform → Recipient keys you manage public age keys (age1…). Results are encrypted with them before they reach BlogSite. Never enter a private key (it is rejected). Replacing a key creates a new version of every affected component. Local approval: the runtime applies new or changed recipient keys only after you approve them in the local interface under “Connections → Central configuration”. Until then the last valid configuration keeps running. Local agent cockpit The local agent home page uses the same status colours: connection, components, running jobs, failures in the last 24 hours, transfers, central configuration, resources and a component list. It loads nothing from the internet. Troubleshooting “Setup required”: choose recipient keys or store the provider secret locally. “Waiting for approval”: open the local interface, review and confirm. Monitoring empty: the runtime needs a current agent version and must sync; older versions report no metrics.',
  ),
  16 => 
  array (
    'slug' => 'mailversand',
    'group' => 'guides',
    'title' => 'Email delivery and agent user sign-in',
    'text' => 'Invitations, password resets and the 6-digit security code are sent by email from an address under brors.net. Configuration Sender: environment variable SECURITY_MAIL_FROM (default security@brors.net). Only addresses in the domains listed in SECURITY_MAIL_DOMAINS (default brors.net) are allowed. Delivery uses the mail service configured under System → Settings. For reliable delivery, SPF, DKIM and DMARC must be set up for brors.net at your mail provider. BlogSite cannot verify this; please check with the provider before inviting people. Flow Invite under Security → Agent users. The link is valid for 72 hours and single-use. The person sets a password (at least 12 characters). There are no default passwords. Sign-in: password, then the code from the email (5 minutes, 5 attempts, a new one at any time without waiting). Forgot password: reset link (60 minutes). All sessions end after a reset. If no email arrives Check the spam folder and the address, look for the send in the audit log, and test the mail settings (“test mail”). Passwords and codes never appear in logs. Emergency access If mail is down, use the recovery passphrase of the local interface (administrators only, local only).',
  ),
  17 => 
  array (
    'slug' => 'agent-installation',
    'group' => 'guides',
    'title' => 'Installing the agent (Windows and Debian/Ubuntu)',
    'text' => 'Besides the Docker image (Docker Desktop), the BlogSite Agent is available as an installation package. The packages contain the runtime (Node.js) and no credentials or keys; these are only created when you pair, in the local data folder. Download: directly from this site (pre-release) – Windows (.msi), Debian/Ubuntu (.deb); checksums: msi, deb. The same files are also available as a GitHub release. System File Windows 64-bit blogsite-agent-0.1.0-x64.msi Debian, Ubuntu (amd64) blogsite-agent_0.1.0_amd64.deb Before installing: verify the file Each file has a matching .sha256 file. The checksum must match; if in doubt, compare it with the checksum in the GitHub release. Windows (PowerShell): Get-FileHash .\\blogsite-agent-0.1.0-x64.msi -Algorithm SHA256 Linux: sha256sum -c blogsite-agent_0.1.0_amd64.deb.sha256 Windows Double-click the MSI and confirm the administrator prompt. The installer is not signed: Windows shows a SmartScreen warning (“More info” → “Run anyway”). Please check the checksum first. The agent starts automatically as the task “BlogSite Agent” (account Local Service, not an administrator) and at every Windows start. In the Start menu choose BlogSite Agent – Oberfläche öffnen (asks for administrator rights because the setup token is in the log). The interface is only reachable on this computer at http://127.0.0.1:8787. In the interface, pair with the pairing code from BlogSite (see Connect), then confirm in BlogSite. Data, configuration (agent.env) and log are in C:\\ProgramData\\BlogSite Agent, accessible only to administrators and the agent. Provider keys belong in agent.env, never in BlogSite. Debian / Ubuntu sudo apt install ./blogsite-agent_0.1.0_amd64.deb sudo blogsite-agent-url The second command shows the setup address with its token. The blogsite-agent service runs hardened under its own user; data is in /var/lib/blogsite-agent, configuration in /etc/blogsite-agent/agent.env (after changes: sudo systemctl restart blogsite-agent). Updating and removing Update: install the new package; pairing and data are kept. There is no automatic update. Remove on Windows: uninstall under “Apps”. Data under ProgramData is kept and can be deleted by hand. Remove on Debian: sudo apt remove blogsite-agent (data kept) or sudo apt purge blogsite-agent (data and user deleted). Limits of this pre-release amd64 only; the Windows installer is unsigned; no package repository and no self-update. Installation, start and removal are tested; a Windows reboot and an update over a newer version are not yet verified.',
  ),
  18 => 
  array (
    'slug' => 'azure-und-mcp-plattform',
    'group' => 'guides',
    'title' => 'Setting up the Azure queue and MCP platform',
    'text' => 'This guide covers jobs via Azure Queue Storage and the public MCP endpoint https://www.brors.org/mcp. You create the Azure resources yourself; BlogSite never provisions them. Privacy boundaries Input arriving via MCP is treated as public. Do not send private content. The queue holds only neutral metadata and a job ID, never passwords, tokens, keys or text. Agents and MCP never publish. A person adopts results and publishes explicitly. Private keys (Azure certificate, age) never leave the runtime and are stored neither on STRATO nor in Azure. Azure setup Create a storage account (Standard, LRS, EU) and a queue; disable shared-key access. In the management center under Azure, create the connection (tenant, account, queue, client ID). BlogSite shows the required Azure CLI commands. Generate the BlogSite certificate and register it in the Entra app; assign Storage Queue Data Message Sender on the queue. For each agent runtime, generate a certificate in the local Azure queue area (the private key stays local), register it publicly in its own Entra app; role Message Processor. On the Azure page the setup status shows each step as done or open. Test connection checks configuration, certificate, Entra sign-in and queue access from BlogSite and sends one neutral test message (60 seconds lifetime, not a job). Test runtime makes the runtime check its own access; the result appears there and under Checks. The Azure page follows this order (1 connection, 2 Azure setup, 3 groups and queue, 4 runtimes, 5 status, 6 test). The public runtime certificate (.cer) can be downloaded in the agent UI (Azure queue area) and, after “Generate certificate”, in BlogSite; the private key never. Connections and groups can be changed with Edit and removed with Delete … (with confirmation). Nothing changes in Azure. Connecting an MCP client Under MCP platform create a personal token (shown once, valid at most 90 days) or sign the client in via OAuth (code with PKCE S256); consent requires your BlogSite login. Tools can be enabled individually; article_create_draft is off by default. Compatibility with real clients has not yet been tested in practice. Agent installation: new options Windows (MSI): properties UI_PORT, AGENT_NAME, AGENT_PROFILE, e.g. msiexec /i agent.msi UI_PORT=8790 AGENT_NAME=Editorial. Debian: questions via debconf, preseedable; values are stored in /etc/blogsite-agent/agent.env. Docker: AGENT_IMAGE is required (pinned version, no latest); AGENT_UI_PORT and AGENT_NAME are optional. If the port is in use, the agent exits with a message (exit code 3). Backup The new tables (Azure, processing groups, jobs, MCP clients/tokens) are part of the normal database backup; tokens are stored as hashes only.',
  ),
  19 => 
  array (
    'slug' => 'connect-api',
    'group' => 'reference',
    'title' => 'Connect API',
    'text' => 'All requests use JSON over HTTPS. Endpoint Purpose POST /api/connect/pair Pairing with code, certificate and proof of possession GET /api/connect/status Status and permissions (signed) POST /api/connect/renew Certificate renewal (signed with the current key) POST /api/connect/agent/sync Registration, heartbeat, scheduler state; response carries the execution grant and commands (function agent.sync) POST /api/connect/agent/events Run started, failed, cancelled, skipped POST /api/connect/agent/results Result as age ciphertext; 201 new, 200 duplicate, 409 different content for the same run identity (function agent.result) POST /api/connect/agent/commands/ack Acknowledge a command POST /api/connect/agent/definition Propose a local definition to the control plane (approved fields only, never secrets; function agent.sync) Signature: HTTP Message Signatures (RFC 9421), algorithm ecdsa-p256-sha256, covered: @method, @target-uri, content-digest (RFC 9530, SHA-256), content-type; parameters created, expires, nonce, keyid (SHA-256 fingerprint of the certificate). Time window ±120 s, validity at most 300 s, each identifier only once. Error responses look uniformly like 401 from outside. Sync fields (version 2, additive): request config{applied_version,checksum,state,error}, capabilities, released; response desired{version,checksum,package} only when it differs. Results and events are accepted only for active or handover assignments (otherwise 409 not_assigned).',
  ),
  20 => 
  array (
    'slug' => 'release-manifest',
    'group' => 'reference',
    'title' => 'Release manifest',
    'text' => 'Every release contains release-manifest.json and SHA256SUMS. The manifest lists version, commit, components (core, agent image with digest, Author App, Compose file), database migrations, Connect API compatibility and all artifacts with SHA-256. Verification is strict: if a file is missing, an extra one is present or a checksum differs, the release is invalid. The downloads on this page are generated only from this installation’s manifest.',
  ),
  21 => 
  array (
    'slug' => 'konfiguration',
    'group' => 'reference',
    'title' => 'Agent configuration',
    'text' => 'Variable Meaning Default AGENT_PROFILE connect, worker, research, mcp, all-in-one connect AGENT_UI_PORT Port of the local interface 8787 AGENT_UI_BIND Bind address (loopback only recommended) 127.0.0.1 AGENT_DATA_DIR Data directory /data ANTHROPIC_API_KEY, OPENAI_API_KEY Provider access, from the environment only – MCP servers and allowed hosts are listed in mcp.json in the data directory.',
  ),
);
