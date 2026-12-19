# Release manifest

Every release contains `release-manifest.json` and `SHA256SUMS`. The manifest lists version, commit, components (core, agent image with **digest**, Author App, Compose file), database migrations, Connect API compatibility and all artifacts with SHA-256.

Verification is strict: if a file is missing, an extra one is present or a checksum differs, the release is invalid. The downloads on [this page](/support/downloads) are generated only from this installation’s manifest.
