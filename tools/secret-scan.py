"""Secret-Scan über alle versionierbaren Dateien (git ls-files --cached --others --exclude-standard). Dev-Tool, SEC-T18."""
import os, re, subprocess, sys
PAT = {
    'age-Geheimschlüssel': re.compile(r'AGE-SECRET-KEY-1[0-9A-Z]{20,}'),
    'PEM-Privatschlüssel': re.compile(r'-----BEGIN (?:RSA |EC |OPENSSH |ENCRYPTED )?PRIVATE KEY-----'),
    'Entra/Azure-Secret': re.compile(r'(?i)(client_secret|ENTRA_CLIENT_SECRET)\s*[=:]\s*["\']?[A-Za-z0-9~._-]{20,}'),
    'Passwort-Zuweisung': re.compile(r'(?i)\b(DB_PASS|DB_PASSWORD|APP_SECRET)\s*=\s*[^\s#]{6,}'),
    'Bearer/JWT': re.compile(r'eyJ[A-Za-z0-9_-]{15,}\.eyJ[A-Za-z0-9_-]{15,}\.[A-Za-z0-9_-]{10,}'),
    'GitHub-Token': re.compile(r'gh[pousr]_[A-Za-z0-9]{30,}'),
    'API-Key (sk-/AKIA)': re.compile(r'\b(sk-[A-Za-z0-9]{32,}|AKIA[0-9A-Z]{16})\b'),
}
ALLOW_FILES = re.compile(r'(^tests/|(^|[\\/])vendor[\\/].*\.md$|\.example$|^docs/|package-lock\.json$|composer\.lock$|^tools/secret-scan\.py$)')
if len(sys.argv) > 1 and os.path.isdir(sys.argv[1]):  # Verzeichnismodus (z. B. fertiges Release-Paket)
    base = sys.argv[1]
    files = [os.path.join(d, n) for d, _, ns in os.walk(base) for n in ns]
else:
    files = subprocess.run(['git', 'ls-files', '--cached', '--others', '--exclude-standard'], capture_output=True, text=True, check=True).stdout.split('\n')
bad = 0
for f in filter(None, files):
    if re.search(r'\.(png|jpg|jpeg|webp|ico|woff2?|zip|age|exe|dll)$', f):
        continue
    try:
        text = open(f, encoding='utf-8', errors='ignore').read()
    except OSError:
        continue
    for name, rx in PAT.items():
        for m in rx.finditer(text):
            line = text.count('\n', 0, m.start()) + 1
            if ALLOW_FILES.search(f) and name in ('Passwort-Zuweisung', 'Bearer/JWT', 'PEM-Privatschlüssel', 'age-Geheimschlüssel'):
                continue
            print(f'FUND {name}: {f}:{line}'); bad += 1
print(f'{len(files)} Dateien geprüft, {bad} Funde')
sys.exit(1 if bad else 0)
