# Connect to BlogSite (Connect)

A connection pairs an agent or app with your BlogSite. Sign-in uses a **certificate** created on the device; the private key never leaves it.

1. In the admin area under **Connections**, create a pairing code (valid 15 minutes, single use).
2. In the agent (local interface) or the app, enter address, name and code and pair.
3. Check the new connection in the admin area (compare the fingerprint) and **confirm** it. Until then it is “pending” and has no permissions.
4. Certificates expire after at most 400 days and can be renewed before expiry. Revocation takes effect immediately.
