# Run the agent with Docker Desktop

1. Install and start Docker Desktop.
2. Use the Compose file from the [downloads](/support/downloads) and run `docker compose up -d`.
3. Open the link with the access token from `docker logs` (local interface, reachable only on this machine, port 8787).
4. Pair as described under [Connect](/support/connect).

The container runs as a normal user with a read-only file system and no extra privileges. Provider keys (for example `ANTHROPIC_API_KEY`) are passed as environment variables only and are never stored or displayed. The data volume holds the connection key and the agent database (`agent.db` with definitions, schedules, runs and pending transfers) – protect it like a password and back it up while the container is stopped (see Backup and restore). The container reports its state at `/healthz`.
