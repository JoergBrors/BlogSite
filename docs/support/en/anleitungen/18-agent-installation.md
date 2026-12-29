# Installing the agent (Windows and Debian/Ubuntu)

Besides the Docker image ([Docker Desktop](/support/docker-desktop)), the BlogSite Agent is available as an installation package. The packages contain the runtime (Node.js) and no credentials or keys; these are only created when you pair, in the local data folder.

**Download:** directly from this site (pre-release) – [Windows (.msi)](/downloads/agent/blogsite-agent-0.2.0-x64.msi), [Debian/Ubuntu (.deb)](/downloads/agent/blogsite-agent_0.1.2_amd64.deb); checksums: [msi](/downloads/agent/blogsite-agent-0.2.0-x64.msi.sha256), [deb](/downloads/agent/blogsite-agent_0.1.2_amd64.deb.sha256). The same files are also available as a [GitHub release](https://github.com/JoergBrors/BlogSite/releases/tag/agent-v0.1.2).

**Note:** The Windows package is already version 0.2.0 (new: catalogs, lookups, enrichment). The Debian package 0.2.0 follows; until then the version 0.1.2 named here applies.

| System | File |
|---|---|
| Windows 64-bit | `blogsite-agent-0.2.0-x64.msi` |
| Debian, Ubuntu (amd64) | `blogsite-agent_0.1.2_amd64.deb` |

## Before installing: verify the file
Each file has a matching `.sha256` file. The checksum must match; if in doubt, compare it with the checksum in the GitHub release.
- Windows (PowerShell): `Get-FileHash .\blogsite-agent-0.2.0-x64.msi -Algorithm SHA256`
- Linux: `sha256sum -c blogsite-agent_0.1.2_amd64.deb.sha256`

## Windows
1. Double-click the MSI and confirm the administrator prompt. **The installer is not signed:** Windows shows a SmartScreen warning (“More info” → “Run anyway”). Please check the checksum first.
2. The agent starts automatically as the task “BlogSite Agent” (account *Local Service*, not an administrator) and at every Windows start.
3. At the end of the installation a **summary** appears (port, profile, paths, next steps; it is also saved as `install-summary.txt` in the program folder). Then choose the desktop icon **BlogSite Agent verwalten** (or the Start menu entry of the same name) (asks for administrator rights because the setup token is in the log). The interface is only reachable on this computer at `http://127.0.0.1:8787`.
4. In the interface, pair with the pairing code from BlogSite (see [Connect](/support/connect)), then confirm in BlogSite.

**Free port:** If the wanted port (default 8787) is taken during installation, the installer picks the next free one and names it in the summary; if it is taken later, the agent uses the next free port at start (address in the log). Use `msiexec /i … UI_PORT=8800` to request a port. The installation log is `C:\ProgramData\BlogSite Agent\install.log` (administrators only; timestamps, port, errors, no keys). For a verbose Windows Installer log: `msiexec /i … /l*v %TEMP%\blogsite-agent-install.log`. A silent install (`/qn`) shows no summary.

Data, configuration (`agent.env`) and log are in `C:\ProgramData\BlogSite Agent`, accessible only to administrators and the agent. Provider keys belong in `agent.env`, never in BlogSite.

## Debian / Ubuntu
```
sudo apt install ./blogsite-agent_0.1.2_amd64.deb
sudo blogsite-agent-url
```
The installation prints a summary (port, paths, commands) and picks the next free port automatically if the wanted one is taken. The second command shows the setup address with its token. The `blogsite-agent` service runs hardened under its own user; data is in `/var/lib/blogsite-agent`, configuration in `/etc/blogsite-agent/agent.env` (after changes: `sudo systemctl restart blogsite-agent`).

## Updating and removing
- **Update:** install the new package; pairing and data are kept. There is no automatic update.
- **Remove on Windows:** uninstall under “Apps”. Data under `ProgramData` is kept and can be deleted by hand.
- **Remove on Debian:** `sudo apt remove blogsite-agent` (data kept) or `sudo apt purge blogsite-agent` (data and user deleted).

## Limits of this pre-release
amd64 only; the Windows installer is unsigned; no package repository and no self-update. Installation, start and removal are tested; a Windows reboot and an update over a newer version are not yet verified.
