# Run the agent with Docker Desktop

1. Install and start Docker Desktop.
2. Use the Compose file from the [downloads](/support/downloads) and run `docker compose up -d`.
3. Open the link with the access token from `docker logs` (local interface, reachable only on this machine, port 8787).
4. Pair as described under [Connect](/support/connect).

The container runs as a normal user with a read-only file system and no extra privileges. Provider keys (for example `ANTHROPIC_API_KEY`) are passed as environment variables only and are never stored or displayed. The data volume holds the connection key and the agent database (`agent.db` with definitions, schedules, runs and pending transfers) – protect it like a password and back it up while the container is stopped (see Backup and restore). The container reports its state at `/healthz`.

## Re-pairing or resetting the agent
**Re-pair (data is kept):** Open the agent UI → **Connections**. If the agent is already paired, there is a **Re-pair** section. Create a new pairing code in BlogSite under *Administration → Connections*, enter it and confirm the new connection in BlogSite. If pairing fails, the existing connection stays unchanged. Please revoke or remove the old connection in BlogSite afterwards.

**Full reset (deletes keys and local state):**
```
docker compose -f agent/docker-compose.yml down
docker volume rm <project>_agent-data      # check the name with "docker volume ls"
docker compose -f agent/docker-compose.yml up -d
```
Then open the setup link from `docker logs <container name>` and pair again. Deleting the volume is irreversible; revoke the old connection in BlogSite afterwards.
