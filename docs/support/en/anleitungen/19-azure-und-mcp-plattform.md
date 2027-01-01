# Setting up the Azure queue and MCP platform

This guide covers jobs via Azure Queue Storage and the public MCP endpoint `https://www.brors.org/mcp`. You create the Azure resources yourself; BlogSite never provisions them.

## Privacy boundaries
- Input arriving via MCP is treated as **public**. Do not send private content.
- The queue holds only neutral metadata and a job ID, never passwords, tokens, keys or text.
- Agents and MCP **never publish**. A person adopts results and publishes explicitly.
- Private keys (Azure certificate, age) never leave the runtime and are stored neither on STRATO nor in Azure.

## Azure setup
1. Create a storage account (Standard, LRS, EU) and a queue; disable shared-key access.
2. In the management center under **Azure**, create the connection (tenant, account, queue, client ID). BlogSite shows the required Azure CLI commands.
3. Generate the BlogSite certificate and register it in the Entra app; assign *Storage Queue Data Message Sender* on the queue.
4. For each agent runtime, generate a certificate in the local **Azure queue** area (the private key stays local), register it publicly in its own Entra app; role *Message Processor*.
5. On the **Azure** page the **setup status** shows each step as done or open. **Test connection** checks configuration, certificate, Entra sign-in and queue access from BlogSite and sends one neutral test message (60 seconds lifetime, not a job). **Test runtime** makes the runtime check its own access; the result appears there and under **Checks**.
6. The Azure page follows this order (1 connection, 2 Azure setup, 3 groups and queue, 4 runtimes, 5 status, 6 test). The public runtime certificate (.cer) can be downloaded in the agent UI (Azure queue area) and, after “Generate certificate”, in BlogSite; the private key never.
6. Connections and groups can be changed with **Edit** and removed with **Delete …** (with confirmation). Nothing changes in Azure.

## Connecting an MCP client
Under **MCP platform** create a personal token (shown once, valid at most 90 days) or sign the client in via OAuth (code with PKCE S256); consent requires your BlogSite login. Tools can be enabled individually; `article_create_draft` is off by default. Compatibility with real clients has not yet been tested in practice.

Tools (selection): read `article_search`, `article_get_public`, `article_list_topics`, `article_list_categories`; draft and revision `article_create_draft`, `article_request_revision` (a new draft for a published article, the article itself stays unchanged); review `article_request_review` (review notes for humans: facts, style, structure, sources); jobs `job_get_status`, `job_get_result`, `job_cancel`. Write tools start disabled and need the `drafts:write` scope (role BlogSite.Author or BlogSite.Editor). Nothing is ever published via MCP.

Results (including revision and review) appear under **Workspace → Agent results**. “View” shows the kind, article, focus or instruction and the job; you read the ciphertext itself locally. Mark a review as “Review done” once handled; adopt a revision as a draft.

Results of public MCP jobs are currently **unencrypted** (ADR-CONNECT-013): the text appears directly under “View result” and can be downloaded as .md. Re-enable encryption under **MCP platform → Set processing group → “Encrypt results with age”**. Drafts in BlogSite always stay encrypted; paste plain results into the Author app.

## Agent installation: new options
- Windows (MSI): properties `UI_PORT`, `AGENT_NAME`, `AGENT_PROFILE`, e.g. `msiexec /i agent.msi UI_PORT=8790 AGENT_NAME=Editorial`.
- Debian: questions via debconf, preseedable; values are stored in `/etc/blogsite-agent/agent.env`.
- Docker: `AGENT_IMAGE` is required (pinned version, no `latest`); `AGENT_UI_PORT` and `AGENT_NAME` are optional.
- If the port is in use, the agent exits with a message (exit code 3).

## Reading articles selectively and losslessly

The public MCP, the public REST API and the protected MCP deliver articles page by page and verifiably: `article_get_version` (version and hashes without content), `article_get_outline` (table of contents), `article_get_section` (one chapter), `article_get_content` (complete, Markdown, text or HTML), plus sources and media. The `contentHash` (SHA-256) covers the complete representation; concatenating all pages reproduces it exactly. Cursors are signed and bound to article, version and format; if the article changes or is withdrawn, pagination ends with a notice. For revisions pass `expectedVersion`, `expectedContentHash` and `idempotencyKey` from `article_get_version`; on mismatch BlogSite rejects with `version_conflict`. Nothing is ever published automatically.

## Backup
The new tables (Azure, processing groups, jobs, MCP clients/tokens) are part of the normal database backup; tokens are stored as hashes only.
