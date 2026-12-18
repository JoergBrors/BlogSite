"""Token-Lint (ADR-012): Farbwerte nur in tokens.css. Lokales Dev-Werkzeug."""
import pathlib, re, sys
root = pathlib.Path(__file__).resolve().parent.parent / 'public' / 'assets'
pat = re.compile(r'#[0-9a-fA-F]{3,8}\b|\b(?:rgb|rgba|hsl|hsla)\(')
bad = 0
for f in sorted(root.rglob('*.css')):
    if f.name == 'tokens.css':
        continue
    for n, line in enumerate(f.read_text(encoding='utf-8').splitlines(), 1):
        if pat.search(line.split('/*')[0]):
            print(f'{f.relative_to(root.parent.parent)}:{n}: Rohwert statt Token: {line.strip()[:80]}')
            bad += 1
print('Token-Lint:', 'FEHLER' if bad else 'ok')
sys.exit(1 if bad else 0)
