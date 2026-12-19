# Backup and restore

Back up regularly:
- the **database** (dump),
- `config/.env` and `config/certs/` (credentials, certificates – store them protected),
- the **age key** (encrypted, offline, separate from the computer).

Do not copy: connection keys of agents and apps. After restoring on another machine, pair again. Test the restore at least once on a different system.
