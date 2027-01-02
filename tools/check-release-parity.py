#!/usr/bin/env python3
"""Prüft, dass build-release.ps1 (Windows) und build-release.sh (Linux/CI) dasselbe Paket zusammenstellen (ADR-RELEASE-001)."""
import re, sys, pathlib

root = pathlib.Path(__file__).resolve().parent.parent
sh = (root / "tools/build-release.sh").read_text(encoding="utf-8")
ps = (root / "tools/build-release.ps1").read_text(encoding="utf-8")

def sh_tools():
    m = re.search(r"for t in ([^;]+); do cp", sh)
    return {t + ".php" for t in m.group(1).split()}

def ps_tools():
    m = re.search(r"foreach \(\$t in ([^)]+)\) \{ Copy-Item", ps)
    return set(re.findall(r"'([^']+)'", m.group(1)))

def sh_dirs():
    m = re.search(r"for d in ([^;]+); do cp -R", sh)
    return set(m.group(1).split())

def ps_dirs():
    d = set(re.findall(r"'(src|templates|migrations|catalogs)'", ps.split("\n")[16]))
    return d | ({"public"} if "'public'" in ps else set())

def sh_files():
    return set(re.findall(r"for f in ([^;]+); do cp", sh)[0].split())

def ps_files():
    return set(re.findall(r"'([^']+)'", re.search(r"foreach \(\$f in ([^)]+)\)", ps).group(1)))

errors = []
for name, a, b in (("Werkzeuge", sh_tools(), ps_tools()), ("Ordner", sh_dirs(), ps_dirs()), ("Dateien", sh_files(), ps_files())):
    if a != b:
        errors.append(f"{name} weichen ab: nur .sh={sorted(a - b)}, nur .ps1={sorted(b - a)}")
for t in sh_tools():
    if not (root / "tools" / t).is_file():
        errors.append(f"tools/{t} fehlt im Repository")
mig = sorted(p.name for p in (root / "migrations").glob("*.sql"))
nums = [m.split("_")[0] for m in mig]
if nums != sorted(nums) or len(set(nums)) != len(nums):
    errors.append(f"Migrationsnummern nicht eindeutig/aufsteigend: {nums}")
# Release-Image muss den Build-Commit erhalten (OP-10: sonst meldet die Runtime ihn als unbekannt)
wf = (root / ".github" / "workflows" / "release-docker.yml").read_text(encoding="utf-8")
if wf.count("BUILD_COMMIT=${{ github.sha }}") < 3:
    errors.append("release-docker.yml reicht BUILD_COMMIT nicht in allen drei Docker-Builds durch")
if errors:
    print("\n".join("FEHLER: " + e for e in errors)); sys.exit(1)
print(f"Release-Skripte konsistent ({len(sh_tools())} Werkzeuge, {len(mig)} Migrationen)")
