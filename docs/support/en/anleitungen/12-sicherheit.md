# Security

- Private content exists on the server only as age ciphertext; the server never decrypts.
- Agents and apps can never publish; publishing needs human approval bound to version and checksum.
- Agent requests are signed (certificate, time window, one-time identifier against replay). Revocation takes effect immediately.
- Secrets (provider keys, private keys) are never in images, repository or logs.
- Please report vulnerabilities confidentially to the address in the imprint, not publicly.
