# Certificates and keys

| Key | Purpose | Where it lives | Backup |
|---|---|---|---|
| age key | encrypt/decrypt content | local only, never on the server | back up encrypted and offline; loss = private drafts unreadable |
| Connection key | sign-in to BlogSite | device of the agent/app | **do not copy**, re-pair when changing computers |

Connection certificates are valid for at most 400 days. Renewal creates a new key pair; the old key is kept until the first successful request with the new one. If you suspect theft: **revoke** the connection in the admin area and pair again.
