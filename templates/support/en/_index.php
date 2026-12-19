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
    'text' => 'Install and start Docker Desktop. Use the Compose file from the downloads and run docker compose up -d. Open the link with the access token from docker logs (local interface, reachable only on this machine, port 8787). Pair as described under Connect. The container runs as a normal user with a read-only file system and no extra privileges. Provider keys (for example ANTHROPIC_API_KEY) are passed as environment variables only and are never stored or displayed. The data volume holds the connection key – protect it like a password.',
  ),
  3 => 
  array (
    'slug' => 'agenten',
    'group' => 'guides',
    'title' => 'Agents',
    'text' => 'Agents pick up jobs (research, summaries) and deliver drafts for human review. They only have the permissions “claim job” and “deliver result” – never publishing or scheduling. Profiles: connect (connection only), worker/research (process jobs), mcp (MCP gateway), all-in-one. The crawler profile only checks the https sources named in an agent (those hosts only, public addresses only). Create agents in the local interface under “Agenten”: name, task, instructions, provider (OpenAI, Anthropic, Google, Azure AI Foundry), sources, approved tools, schedule and limits. Human review is mandatory; agents never publish. An agent definition is plain configuration (task, provider, allowed sources and tools, limits). It always requires review of the results. Private content is not sent to AI providers.',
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
    'text' => 'Back up regularly: the database (dump), config/.env and config/certs/ (credentials, certificates – store them protected), the age key (encrypted, offline, separate from the computer). Do not copy: connection keys of agents and apps. After restoring on another machine, pair again. Test the restore at least once on a different system.',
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
    'slug' => 'connect-api',
    'group' => 'reference',
    'title' => 'Connect API',
    'text' => 'All requests use JSON over HTTPS. Endpoint Purpose POST /api/connect/pair Pairing with code, certificate and proof of possession GET /api/connect/status Status and permissions (signed) POST /api/connect/renew Certificate renewal (signed with the current key) /api/agent/jobs/* Claim jobs and deliver results (signed, only with matching permissions) Signature: HTTP Message Signatures (RFC 9421), algorithm ecdsa-p256-sha256, covered: @method, @target-uri, content-digest (RFC 9530, SHA-256), content-type; parameters created, expires, nonce, keyid (SHA-256 fingerprint of the certificate). Time window ±120 s, validity at most 300 s, each identifier only once. Error responses look uniformly like 401 from outside.',
  ),
  15 => 
  array (
    'slug' => 'release-manifest',
    'group' => 'reference',
    'title' => 'Release manifest',
    'text' => 'Every release contains release-manifest.json and SHA256SUMS. The manifest lists version, commit, components (core, agent image with digest, Author App, Compose file), database migrations, Connect API compatibility and all artifacts with SHA-256. Verification is strict: if a file is missing, an extra one is present or a checksum differs, the release is invalid. The downloads on this page are generated only from this installation’s manifest.',
  ),
  16 => 
  array (
    'slug' => 'konfiguration',
    'group' => 'reference',
    'title' => 'Agent configuration',
    'text' => 'Variable Meaning Default AGENT_PROFILE connect, worker, research, mcp, all-in-one connect AGENT_UI_PORT Port of the local interface 8787 AGENT_UI_BIND Bind address (loopback only recommended) 127.0.0.1 AGENT_DATA_DIR Data directory /data ANTHROPIC_API_KEY, OPENAI_API_KEY Provider access, from the environment only – MCP servers and allowed hosts are listed in mcp.json in the data directory.',
  ),
);
