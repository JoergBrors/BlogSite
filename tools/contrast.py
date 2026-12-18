"""WCAG-Kontrastprüfung der BDS-Tokens (lokales Dev-Tool, nicht für STRATO)."""
def lum(h):
    h = h.lstrip('#'); c = [int(h[i:i+2], 16) / 255 for i in (0, 2, 4)]
    c = [x / 12.92 if x <= 0.03928 else ((x + 0.055) / 1.055) ** 2.4 for x in c]
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]
def ratio(a, b):
    la, lb = sorted((lum(a), lum(b)), reverse=True); return (la + 0.05) / (lb + 0.05)
themes = {
 'light': dict(bg='#f4f6fb', surface='#ffffff', ink='#141a29', muted='#4a5468', accent='#1a4fc4', accent_ink='#ffffff', research='#6a3fb0', glass='#f8f9fd', soft='#dfe8ff', rsoft='#ece3ff'),
 'dark': dict(bg='#0e1220', surface='#171c2e', ink='#eef1fa', muted='#aab3c9', accent='#7ea2ff', accent_ink='#0b1226', research='#b79bff', glass='#1a2036', soft='#24305a', rsoft='#302552'),
}
pairs = [('ink','bg'),('ink','surface'),('muted','surface'),('muted','bg'),('accent','surface'),('accent','bg'),('accent_ink','accent'),('research','surface'),('ink','glass'),('muted','glass'),('accent','glass'),('accent','soft'),('research','rsoft')]
bad = 0
for n, t in themes.items():
    for a, b in pairs:
        r = ratio(t[a], t[b]); ok = r >= 4.5
        bad += not ok
        print(f"{n:5} {a:10} on {b:8} {r:5.2f} {'OK' if ok else 'FAIL'}")
raise SystemExit(1 if bad else 0)
