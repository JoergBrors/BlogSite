# Provider credentials

Agents call AI providers with their own credentials. These belong **only in the environment of the container or runner**, never in BlogSite, never in Git, never in an image and never in an agent definition.

| Provider | Variable | Further settings |
|---|---|---|
| OpenAI | `OPENAI_API_KEY` | Model name in the agent definition |
| Anthropic | `ANTHROPIC_API_KEY` | Model name in the agent definition |
| Google (Gemini) | `GOOGLE_API_KEY` | Model name in the agent definition |
| Azure AI Foundry | `AZURE_AI_API_KEY`, `AZURE_AI_ENDPOINT` | Deployment name as model; the endpoint must be `https://<name>.openai.azure.com` (or `services.ai.azure.com`) |

## How to set them

1. Docker Desktop: list the variable name under `environment` in the Compose file and read the value from a local `.env` file (not in the repository) or a Docker secret.
2. Restart the agent. The local interface only shows “set” or “not set” per variable, never the value.
3. Create the agent under “Agenten” and choose the provider.

## Important

- Private drafts and content never go to providers; agents only receive their instructions and public sources.
- Set spending limits with the provider and in the agent (cost limit per run).
- If you suspect exposure: revoke the key with the provider immediately and set a new one.
- The agent connection to BlogSite does not need these keys; it uses its own certificate.
