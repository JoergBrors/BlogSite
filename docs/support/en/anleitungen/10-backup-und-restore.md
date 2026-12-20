# Backup and restore

Back up regularly:
- the **database** (dump),
- `config/.env` and `config/certs/` (credentials, certificates – store them protected),
- the **age key** (encrypted, offline, separate from the computer).

Do not copy: connection keys of agents and apps. After restoring on another machine, pair again. Test the restore at least once on a different system.

## Agent data volume
The agent's data volume holds `agent.db` (definitions, schedules, runs, pending transfers). Back it up **with the container stopped** (`docker compose stop`) by copying the volume; the agent also makes its own backup before every database migration. After a restore the agent starts with the saved schedules; it catches up missed runs only within the catch-up window and resends pending transfers. Do not copy the connection key in the volume to other machines.
