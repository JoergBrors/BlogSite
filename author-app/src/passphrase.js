// Passphrase-Regeln für die lokale Schlüsseldatei (age/scrypt). Der Schutz hängt allein an der Passphrase: Wer die Schlüsseldatei hat,
// kann offline beliebig raten. Deshalb: Mindestlänge, keine offensichtlichen Muster, Empfehlung für lange Wortfolgen.
// Bewusst ohne Wörterbuch-Abhängigkeit (klein, offline); die Regeln sind eine Untergrenze, kein Stärkenachweis.
export const MIN_PASSPHRASE = 12;
export const RECOMMENDED = 20;

const COMMON = ['passwort', 'password', 'kennwort', 'qwertz', 'qwerty', 'asdfgh', 'letmein', 'willkommen', 'iloveyou', 'welcome', 'admin', 'geheim', 'blogsite', 'changeme', 'hallo', 'sommer', 'winter', 'master', 'login', 'abc123', 'test1234'];

const len = (s) => Array.from(s).length;

/** Entfernt bekannte Wörter und Läufe (aaaa, 1234, dcba), damit nur "echte" Zeichen gezählt werden. */
export function effectiveCharacters(p) {
  let s = p.toLowerCase().normalize('NFKD').replace(/[^\p{L}\p{N}]/gu, '');
  for (const w of COMMON) s = s.split(w).join('');
  const cs = Array.from(s);
  const keep = [];
  for (let i = 0; i < cs.length;) {
    let j = i + 1;
    const step = cs[i + 1] !== undefined ? cs[i + 1].codePointAt(0) - cs[i].codePointAt(0) : null;
    if (step !== null && Math.abs(step) <= 1) {
      while (j < cs.length && cs[j].codePointAt(0) - cs[j - 1].codePointAt(0) === step) j++;
    }
    if (j - i >= 4) { i = j; continue; } // Lauf aus ≥ 4 gleichen oder aufeinanderfolgenden Zeichen
    keep.push(cs[i]); i++;
  }
  return keep.join('');
}

/** @returns {{ok:boolean, errors:string[], level:'unzureichend'|'ausreichend'|'gut'|'stark', hint:string}} */
export function checkPassphrase(p) {
  const errors = [];
  if (typeof p !== 'string' || len(p) < MIN_PASSPHRASE) errors.push(`mindestens ${MIN_PASSPHRASE} Zeichen`);
  else {
    if (new Set(Array.from(p)).size < 6) errors.push('zu wenige verschiedene Zeichen');
    if (/^(.{1,4})\1+$/su.test(p)) errors.push('besteht nur aus einem wiederholten Muster');
    if (effectiveCharacters(p).length < 8) errors.push('zu vorhersehbar (bekannte Wörter, Zeichenfolgen oder Wiederholungen)');
    if (/^\d+$/.test(p)) errors.push('darf nicht nur aus Ziffern bestehen');
  }
  const n = typeof p === 'string' ? len(p) : 0;
  const words = typeof p === 'string' ? p.split(/[\s._-]+/u).filter((w) => w.length >= 3).length : 0;
  const level = errors.length ? 'unzureichend' : n >= RECOMMENDED || words >= 4 && n >= 16 ? 'stark' : n >= 16 ? 'gut' : 'ausreichend';
  const hint = errors.length ? `Noch nicht zulässig: ${errors[0]}.` : level === 'stark' ? 'Stark. Gut zu merken und schwer zu erraten.' : `Zulässig (${level}). Empfehlung: mindestens ${RECOMMENDED} Zeichen oder 4 zufällige Wörter, die nirgends sonst verwendet werden.`;
  return { ok: errors.length === 0, errors, level, hint };
}
