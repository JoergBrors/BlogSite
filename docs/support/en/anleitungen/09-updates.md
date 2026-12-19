# Updates

1. Read the release notes and compatibility under [Downloads](/support/downloads).
2. Back up the database ([Backup and restore](/support/backup-und-restore)).
3. Upload the new version. Missing database migrations are applied automatically on the first request.
4. Update the agent image: enter the new version (with digest) in the Compose file, run `docker compose pull && docker compose up -d`. The data volume and the connection are kept.

Releases have checksums (`SHA256SUMS`) and a manifest; verify them before installing.
